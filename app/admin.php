<?php
declare(strict_types=1);

require_once __DIR__ . '/loyalty.php';
require_once __DIR__ . '/engagement.php';

function setupTokenHash(): string
{
    $hash = multicashEnv('SETUP_TOKEN_HASH') ?: @file_get_contents(dirname(__DIR__) . '/storage/setup-token.sha256');
    return is_string($hash) && preg_match('/^[a-f0-9]{64}$/D', trim($hash)) ? trim($hash) : '';
}

function localSetupAllowed(array $server): bool
{
    $host = strtolower((string) ($server['HTTP_HOST'] ?? ''));
    return in_array($server['REMOTE_ADDR'] ?? '', ['127.0.0.1','::1'], true) &&
        (bool) preg_match('/^(localhost|127\.0\.0\.1|\[::1\])(:\d{1,5})?$/D', $host) &&
        empty($server['HTTP_FORWARDED']) && empty($server['HTTP_X_FORWARDED_FOR']) &&
        empty($server['HTTP_X_FORWARDED_PROTO']) && (empty($server['HTTPS']) || $server['HTTPS'] === 'off');
}

function remoteSetupAvailable(array $server): bool
{
    return !empty($server['HTTPS']) && strtolower((string) $server['HTTPS']) !== 'off' && setupTokenHash() !== '';
}

function validRemoteSetup(array $server, mixed $token): bool
{
    return remoteSetupAvailable($server) && is_string($token) && strlen($token) >= 32 && strlen($token) <= 128 &&
        hash_equals(setupTokenHash(), hash('sha256', $token));
}

function userEmail(mixed $value): string
{
    $email = strtolower(inputText($value, 254));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new ValidationException('E-mail inválido.');
    }
    return $email;
}

function passwordValue(mixed $value): string
{
    if (!is_string($value) || strlen($value) < 12 || strlen($value) > 72) {
        throw new ValidationException('A senha deve ter entre 12 e 72 bytes.');
    }
    return $value;
}

function createUser(PDO $db, array $data, ?int $actor, bool $first = false): int
{
    $name = inputText($data['name'] ?? '', 120);
    $email = userEmail($data['email'] ?? '');
    $hash = password_hash(passwordValue($data['password'] ?? ''), PASSWORD_DEFAULT);
    $role = $first ? 'admin' : inputText($data['role'] ?? '', 20);
    if (!in_array($role, ['admin','operator'], true)) {
        throw new ValidationException('Perfil inválido.');
    }
    return atomic($db, function () use ($db,$name,$email,$hash,$role,$actor,$first): int {
        if ($first && queryOne($db, 'SELECT id FROM users LIMIT 1')) {
            throw new ValidationException('A configuração inicial já foi concluída.');
        }
        if (queryOne($db, 'SELECT id FROM users WHERE email=?', [$email])) {
            throw new ValidationException('E-mail já cadastrado.');
        }
        executeSql($db, 'INSERT INTO users(name,email,password_hash,role,created_at) VALUES (?,?,?,?,?)',
            [$name,$email,$hash,$role,utcNow()]);
        $id = (int) $db->lastInsertId();
        auditEvent($db, $actor, 'user.create', ['id' => $id]);
        return $id;
    });
}

function authenticate(PDO $db, string $email, string $password, string $remote): ?array
{
    $ip = hash('sha256', $remote);
    $now = time();
    $attempt = queryOne($db, 'SELECT * FROM login_attempts WHERE ip_hash=?', [$ip]);
    if ($attempt && (int) $attempt['since'] > $now - 900 && (int) $attempt['attempts'] >= 5) {
        throw new ValidationException('Muitas tentativas. Aguarde 15 minutos.');
    }
    $user = queryOne($db, 'SELECT * FROM users WHERE email=? AND active=1', [strtolower(trim($email))]);
    if ($user && password_verify($password, $user['password_hash'])) {
        executeSql($db, 'DELETE FROM login_attempts WHERE ip_hash=?', [$ip]);
        return $user;
    }
    atomic($db, function () use ($db,$ip,$now): void {
        $row = queryOne($db, 'SELECT * FROM login_attempts WHERE ip_hash=?', [$ip]);
        if (!$row || (int) $row['since'] <= $now - 900) {
            executeSql($db, 'INSERT OR REPLACE INTO login_attempts(ip_hash,attempts,since) VALUES (?,1,?)', [$ip,$now]);
        } else {
            executeSql($db, 'UPDATE login_attempts SET attempts=attempts+1 WHERE ip_hash=?', [$ip]);
        }
    });
    return null;
}

function saveSettings(PDO $db, array $data, int $actor): void
{
    $name = inputText($data['program_name'] ?? '', 100);
    $rate = decimalScaled($data['rate'] ?? '', 10000);
    $min = decimalScaled($data['min'] ?? '', 999999999);
    $max = decimalScaled($data['max'] ?? '', 999999999);
    $cap = decimalScaled($data['cap'] ?? '', 10000);
    if ($max > 0 && $min > $max) {
        throw new ValidationException('O limite máximo deve ser maior ou igual ao mínimo.');
    }
    $months = inputInt($data['months'] ?? '', 1, 120);
    $current = queryOne($db, 'SELECT inactive_days,prearrival_days,survey_delay_hours,points_per_real,referral_cents FROM settings WHERE id=1');
    $delay = (int) $current['survey_delay_hours'];
    $inactive = (int) $current['inactive_days'];
    $prearrival = (int) $current['prearrival_days'];
    $points = isset($data['points_per_real']) ? inputInt($data['points_per_real'], 0, 1000) : (int) $current['points_per_real'];
    $referral = isset($data['referral']) ? decimalScaled($data['referral'], 999999999) : (int) $current['referral_cents'];
    $url = rtrim(inputText($data['public_url'] ?? '', 500), '/');
    $parts = parse_url($url);
    if (!filter_var($url, FILTER_VALIDATE_URL) || !$parts || !isset($parts['host'], $parts['scheme']) ||
        isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment']) ||
        ($parts['scheme'] !== 'https' && !($parts['scheme'] === 'http' && in_array($parts['host'], ['localhost','127.0.0.1'], true)))) {
        throw new ValidationException('Use uma URL HTTPS pública ou HTTP em localhost.');
    }
    atomic($db, function () use ($db,$name,$rate,$min,$max,$cap,$months,$delay,$inactive,$prearrival,$points,$referral,$url,$actor): void {
        executeSql($db, 'UPDATE settings SET program_name=?,rate_bps=?,min_redeem_cents=?,max_redeem_cents=?,
            purchase_limit_bps=?,validity_months=?,survey_delay_hours=?,inactive_days=?,prearrival_days=?,points_per_real=?,referral_cents=?,public_url=? WHERE id=1',
            [$name,$rate,$min,$max,$cap,$months,$delay,$inactive,$prearrival,$points,$referral,$url]);
        auditEvent($db, $actor, 'settings.update');
    });
}

function saveCategory(PDO $db, array $data, int $actor, ?int $id = null): void
{
    $name = inputText($data['name'] ?? '', 80);
    $minimum = ($data['min_nights'] ?? '') === '' ? null : inputInt($data['min_nights'], 0, 100000);
    atomic($db, function () use ($db,$name,$minimum,$actor,$id): void {
        if (queryOne($db, 'SELECT id FROM categories WHERE name=? AND id!=?', [$name,$id ?? 0]) ||
            ($minimum !== null && queryOne($db, 'SELECT id FROM categories WHERE min_nights=? AND id!=?', [$minimum,$id ?? 0]))) {
            throw new ValidationException('Nome ou quantidade mínima já cadastrados.');
        }
        if ($id !== null) {
            if (!queryOne($db, 'SELECT id FROM categories WHERE id=?', [$id])) throw new ValidationException('Categoria não encontrada.');
            executeSql($db, 'UPDATE categories SET name=?,min_nights=? WHERE id=?', [$name,$minimum,$id]);
        } else {
            executeSql($db, 'INSERT INTO categories(name,min_nights) VALUES (?,?)', [$name,$minimum]);
            $id = (int) $db->lastInsertId();
        }
        foreach (queryRows($db, 'SELECT DISTINCT customer_id FROM stays WHERE arrival_date IS NOT NULL AND cancelled=0') as $row) {
            applyNightCategory($db, (int) $row['customer_id']);
        }
        auditEvent($db, $actor, 'category.save', ['id'=>$id]);
    });
}

function saveRule(PDO $db, array $data, int $actor, ?int $id): void
{
    $name = inputText($data['name'] ?? '', 100);
    $category = empty($data['category_id']) ? null : inputInt($data['category_id'], 1, PHP_INT_MAX);
    $type = mb_strtolower(inputText($data['stay_type'] ?? '', 80, false)) ?: null;
    $rate = decimalScaled($data['rate'] ?? '', 10000);
    atomic($db, function () use ($db,$name,$category,$type,$rate,$actor,$id): void {
        if ($category !== null && !queryOne($db, 'SELECT id FROM categories WHERE id=? AND active=1', [$category])) {
            throw new ValidationException('Categoria indisponível.');
        }
        if ($id !== null) {
            if (!queryOne($db, 'SELECT id FROM cashback_rules WHERE id=?', [$id])) {
                throw new ValidationException('Regra não encontrada.');
            }
            executeSql($db, 'UPDATE cashback_rules SET name=?,category_id=?,stay_type=?,rate_bps=? WHERE id=?',
                [$name,$category,$type,$rate,$id]);
        } else {
            executeSql($db, 'INSERT INTO cashback_rules(name,category_id,stay_type,rate_bps) VALUES (?,?,?,?)',
                [$name,$category,$type,$rate]);
            $id = (int) $db->lastInsertId();
        }
        auditEvent($db, $actor, 'rule.save', ['id' => $id]);
    });
}

function toggleRecord(PDO $db, string $table, int $id, int $actor): void
{
    if (!in_array($table, ['categories','cashback_rules','point_rewards','users'], true) || ($table === 'users' && $id === $actor)) {
        throw new ValidationException('Ação indisponível.');
    }
    atomic($db, function () use ($db,$table,$id,$actor): void {
        if (!executeSql($db, "UPDATE $table SET active=1-active WHERE id=?", [$id])) {
            throw new ValidationException('Registro não encontrado.');
        }
        if ($table === 'categories') {
            foreach (queryRows($db, 'SELECT id FROM customers') as $customer) applyNightCategory($db, (int) $customer['id']);
        }
        auditEvent($db, $actor, 'record.toggle', ['table' => $table, 'id' => $id]);
    });
}

function saveChannels(PDO $db, array $data, int $actor): void
{
    $host = inputText($data['smtp_host'] ?? '', 253, false);
    $port = inputInt($data['smtp_port'] ?? '', 1, 65535);
    $mode = inputText($data['smtp_mode'] ?? '', 20);
    $user = inputText($data['smtp_user'] ?? '', 254, false);
    $from = inputText($data['mail_from'] ?? '', 254, false);
    $phone = inputText($data['wa_phone_id'] ?? '', 40, false);
    $waba = inputText($data['wa_waba_id'] ?? '', 40, false);
    $version = inputText($data['wa_version'] ?? '', 10, false);
    if (($host !== '' && !preg_match('/^[a-zA-Z0-9.-]+$/D', $host)) ||
        !in_array($mode, ['starttls','tls'], true) || ($from !== '' && !filter_var($from, FILTER_VALIDATE_EMAIL)) ||
        ($phone !== '' && !ctype_digit($phone)) || ($waba !== '' && !ctype_digit($waba)) ||
        ($version !== '' && !preg_match('/^v\d{1,3}\.\d{1,2}$/D', $version))) {
        throw new ValidationException('Configuração de canal inválida.');
    }
    $smtp = inputText($data['smtp_secret'] ?? '', 1024, false);
    $wa = inputText($data['wa_secret'] ?? '', 4096, false);
    atomic($db, function () use ($db,$host,$port,$mode,$user,$from,$phone,$waba,$version,$smtp,$wa,$data,$actor): void {
        executeSql($db, 'UPDATE settings SET smtp_host=?,smtp_port=?,smtp_mode=?,smtp_user=?,mail_from=?,
            wa_phone_id=?,wa_waba_id=?,wa_version=? WHERE id=1', [$host,$port,$mode,$user,$from,$phone,$waba,$version]);
        if ($smtp !== '' || isset($data['clear_smtp'])) {
            executeSql($db, 'UPDATE settings SET smtp_secret=? WHERE id=1', [sealSecret($smtp)]);
        }
        if ($wa !== '' || isset($data['clear_wa'])) {
            executeSql($db, 'UPDATE settings SET wa_secret=? WHERE id=1', [sealSecret($wa)]);
        }
        auditEvent($db, $actor, 'channels.update');
    });
}

function saveNotice(PDO $db, array $data, int $actor): void
{
    $event = inputText($data['event'] ?? '', 40);
    $channel = inputText($data['channel'] ?? '', 20);
    if (!isset(NOTICE_EVENTS[$event]) || !in_array($channel, ['email','whatsapp'], true)) {
        throw new ValidationException('Notificação inválida.');
    }
    $body = inputText($data['body'] ?? '', 3000);
    $subject = inputText($data['subject'] ?? '', 180, $channel === 'email');
    validateTemplate($body);
    validateTemplate($subject);
    $name = $channel === 'whatsapp' ? inputText($data['template_name'] ?? '', 512, false) : '';
    $lang = $channel === 'whatsapp' ? inputText($data['language'] ?? 'pt_BR', 10) : 'pt_BR';
    if (($name !== '' && !preg_match('/^[a-z0-9_]{1,512}$/D', $name)) ||
        !preg_match('/^[a-z]{2}(_[A-Z]{2})?$/D', $lang)) {
        throw new ValidationException('Nome ou idioma do modelo inválido.');
    }
    $enabled = isset($data['enabled']) ? 1 : 0;
    atomic($db, function () use ($db,$event,$channel,$body,$subject,$name,$lang,$enabled,$actor): void {
        $old = queryOne($db, 'SELECT * FROM notification_templates WHERE event=? AND channel=?', [$event,$channel]);
        $settings = queryOne($db, 'SELECT * FROM settings WHERE id=1');
        $status = $channel === 'whatsapp' && ($old['body'] !== $body || $old['template_name'] !== $name ||
            $old['language'] !== $lang) ? 'draft' : $old['status'];
        if ($enabled && $channel === 'whatsapp' &&
            ($status !== 'approved' || $settings['wa_secret'] === '' || $settings['wa_phone_id'] === '' ||
             $settings['wa_waba_id'] === '' || $settings['wa_version'] === '')) {
            throw new ValidationException('Configure e sincronize um modelo WhatsApp aprovado antes de ativar.');
        }
        if ($enabled && $channel === 'email' &&
            ($settings['smtp_host'] === '' || $settings['mail_from'] === '')) {
            throw new ValidationException('Configure o SMTP antes de ativar o e-mail.');
        }
        if ($enabled && !str_starts_with($settings['public_url'], 'https://')) {
            throw new ValidationException('Configure uma URL pública HTTPS antes de ativar envios.');
        }
        executeSql($db, 'UPDATE notification_templates SET enabled=?,subject=?,body=?,template_name=?,language=?,status=?
            WHERE event=? AND channel=?', [$enabled,$subject,$body,$name,$lang,$status,$event,$channel]);
        auditEvent($db, $actor, 'notification.update', ['event' => $event, 'channel' => $channel]);
    });
}

function manageMetaTemplate(PDO $db, string $event, bool $submit, int $actor): void
{
    if (!isset(NOTICE_EVENTS[$event])) {
        throw new ValidationException('Notificação inválida.');
    }
    $template = queryOne($db, "SELECT * FROM notification_templates WHERE event=? AND channel='whatsapp'", [$event]);
    $settings = queryOne($db, 'SELECT * FROM settings WHERE id=1');
    if ($submit) {
        submitMetaTemplate($settings, $template);
        $status = 'pending';
    } else {
        $status = metaTemplateStatus($settings, $template['template_name'], $template['language'], $template['body']);
    }
    executeSql($db, "UPDATE notification_templates SET status=?,enabled=CASE WHEN ?='approved' THEN enabled ELSE 0 END
        WHERE event=? AND channel='whatsapp'", [$status,$status,$event]);
    auditEvent($db, $actor, $submit ? 'template.submit' : 'template.sync', ['event' => $event, 'status' => $status]);
}

function rotateApiKey(PDO $db, int $actor, bool $revoke): ?string
{
    $key = $revoke ? null : bin2hex(random_bytes(32));
    atomic($db, function () use ($db,$actor,$key): void {
        executeSql($db, 'UPDATE settings SET api_key_hash=? WHERE id=1', [$key === null ? null : hash('sha256', $key)]);
        auditEvent($db, $actor, $key === null ? 'api.revoke' : 'api.rotate');
    });
    return $key;
}

function saveCampaign(PDO $db, array $data, int $actor, ?int $id): void
{
    $title = inputText($data['title'] ?? '', 120);
    $message = inputText($data['message'] ?? '', 1000);
    $category = empty($data['category_id']) ? null : inputInt($data['category_id'], 1, PHP_INT_MAX);
    $cost = decimalScaled($data['cost'] ?? '0', 999999999);
    $date = inputText($data['scheduled_at'] ?? '', 16);
    $local = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $date, new DateTimeZone('America/Sao_Paulo'));
    if (!$local || $local->format('Y-m-d\TH:i') !== $date) {
        throw new ValidationException('Data de agendamento inválida.');
    }
    $scheduled = $local->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    $status = isset($data['schedule']) ? 'scheduled' : 'draft';
    if ($status === 'scheduled' && $scheduled <= utcNow()) {
        throw new ValidationException('Agende a campanha para uma data futura.');
    }
    atomic($db, function () use ($db,$title,$message,$category,$cost,$scheduled,$status,$actor,$id): void {
        if ($status === 'scheduled' && !queryOne($db,
            "SELECT event FROM notification_templates WHERE event='campaign' AND enabled=1")) {
            throw new ValidationException('Ative um canal de campanha antes de agendar.');
        }
        if ($category !== null && !queryOne($db, 'SELECT id FROM categories WHERE id=? AND active=1', [$category])) {
            throw new ValidationException('Categoria indisponível.');
        }
        if ($id !== null) {
            if (!executeSql($db, "UPDATE campaigns SET title=?,message=?,category_id=?,cost_cents=?,scheduled_at=?,status=?
                WHERE id=? AND status!='queued'", [$title,$message,$category,$cost,$scheduled,$status,$id])) {
                throw new ValidationException('Campanha não editável.');
            }
        } else {
            executeSql($db, 'INSERT INTO campaigns(title,message,category_id,cost_cents,scheduled_at,status) VALUES (?,?,?,?,?,?)',
                [$title,$message,$category,$cost,$scheduled,$status]);
            $id = (int) $db->lastInsertId();
        }
        auditEvent($db, $actor, 'campaign.save', ['id' => $id, 'status' => $status]);
    });
}
