<?php
declare(strict_types=1);

require_once __DIR__ . '/admin.php';

function platformDatabase(): PDO
{
    if (mysqlConfigured()) {
        $db = mysqlOpen('platform');
        mysqlInstallSchema($db);
        mysqlEnsureSharedTenants($db);
        return $db;
    }
    $path = platformPath();
    if (!is_dir(dirname($path))) throw new RuntimeException('Diretório da plataforma indisponível.');
    $db = new PDO('sqlite:' . $path, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $db->exec('PRAGMA foreign_keys=ON');
    $db->exec('PRAGMA busy_timeout=5000');
    $db->exec('PRAGMA journal_mode=WAL');
    $version = (int) $db->query('PRAGMA user_version')->fetchColumn();
    if ($version > 6) throw new RuntimeException('Versão da plataforma incompatível.');
    if ($version === 0) {
        atomic($db, function () use ($db): void {
            if ((int) $db->query('PRAGMA user_version')->fetchColumn() === 0) {
                $db->exec(file_get_contents(__DIR__ . '/platform.sql'));
            }
        });
    }
    // Preserve the original database and its encryption key in place.
    if (is_file(legacyDatabasePath()) && filesize(legacyDatabasePath()) > 0 &&
        !queryOne($db, "SELECT id FROM tenants WHERE id='legacy'")) {
        atomic($db, function () use ($db): void {
            if (queryOne($db, "SELECT id FROM tenants WHERE id='legacy'")) return;
            $legacy = connectDatabase(legacyDatabasePath());
            $settings = queryOne($legacy, 'SELECT program_name FROM settings WHERE id=1');
            executeSql($db, "INSERT INTO tenants(id,slug,name,status,created_at) VALUES ('legacy','principal',?,'active',?)",
                [$settings['program_name'] ?? 'Hotel principal', utcNow()]);
            foreach (queryRows($legacy, 'SELECT name,hotel,email,phone,status,created_at,contacted_at FROM commercial_requests') as $request) {
                executeSql($db, 'INSERT INTO commercial_requests(name,hotel,email,phone,status,created_at,contacted_at) VALUES (?,?,?,?,?,?,?)',
                    array_values($request));
            }
            if ((int) $db->query('PRAGMA user_version')->fetchColumn() >= 2) {
                registerExistingTenant($db, ['id'=>'legacy','status'=>'active'], $legacy);
            }
        });
    }
    if ((int) $db->query('PRAGMA user_version')->fetchColumn() === 1) {
        atomic($db, function () use ($db): void {
            if ((int) $db->query('PRAGMA user_version')->fetchColumn() !== 1) return;
            $db->exec(file_get_contents(__DIR__ . '/platform-migrate-2.sql'));
            foreach (queryRows($db, 'SELECT * FROM tenants') as $tenant) {
                $hotel = is_file(tenantDatabasePath($tenant)) ? connectDatabase(tenantDatabasePath($tenant)) : null;
                registerExistingTenant($db, $tenant, $hotel);
            }
        });
    }
    if ((int) $db->query('PRAGMA user_version')->fetchColumn() === 2) {
        atomic($db, function () use ($db): void {
            if ((int) $db->query('PRAGMA user_version')->fetchColumn() !== 2) return;
            $db->exec(file_get_contents(__DIR__ . '/platform-migrate-3.sql'));
            foreach (queryRows($db, 'SELECT * FROM tenants') as $tenant) {
                if (is_file(tenantDatabasePath($tenant))) {
                    registerExistingApiKey($db, $tenant['id'], connectDatabase(tenantDatabasePath($tenant)));
                }
            }
        });
    }
    if ((int) $db->query('PRAGMA user_version')->fetchColumn() === 3) {
        atomic($db, function () use ($db): void {
            if ((int) $db->query('PRAGMA user_version')->fetchColumn() === 3) {
                $db->exec(file_get_contents(__DIR__ . '/platform-migrate-4.sql'));
            }
        });
    }
    if ((int) $db->query('PRAGMA user_version')->fetchColumn() === 4) {
        atomic($db, function () use ($db): void {
            if ((int) $db->query('PRAGMA user_version')->fetchColumn() === 4) {
                $db->exec(file_get_contents(__DIR__ . '/platform-migrate-5.sql'));
            }
        });
    }
    if ((int) $db->query('PRAGMA user_version')->fetchColumn() === 5) {
        atomic($db, function () use ($db): void {
            if ((int) $db->query('PRAGMA user_version')->fetchColumn() === 5) {
                $db->exec(file_get_contents(__DIR__ . '/platform-migrate-6.sql'));
            }
        });
    }
    return $db;
}

function registerExistingTenant(PDO $platform, array $tenant, ?PDO $hotel): void
{
    $status = $tenant['status'] === 'active' ? 'active' : 'suspended';
    executeSql($platform, 'INSERT OR IGNORE INTO platform_subscriptions(tenant_id,plan_slug,status,created_at,activated_at)
        VALUES (?,\'legacy\',?,?,?)', [$tenant['id'],$status,utcNow(),$status === 'active' ? utcNow() : null]);
    if (!$hotel) return;
    if ((int) $platform->query('PRAGMA user_version')->fetchColumn() >= 3) registerExistingApiKey($platform, $tenant['id'], $hotel);
    foreach (queryRows($hotel, 'SELECT id,email FROM users') as $user) {
        executeSql($platform, 'INSERT OR IGNORE INTO platform_accounts(tenant_id,user_id,email) VALUES (?,?,?)',
            [$tenant['id'],$user['id'],strtolower(trim($user['email']))]);
    }
}

function registerExistingApiKey(PDO $platform, string $tenantId, PDO $hotel): void
{
    $settings = queryOne($hotel, 'SELECT api_key_hash FROM settings WHERE id=1');
    if (!empty($settings['api_key_hash'])) {
        executeSql($platform, 'INSERT OR IGNORE INTO platform_api_keys(key_hash,tenant_id) VALUES (?,?)',
            [$settings['api_key_hash'],$tenantId]);
    }
}

function apiTenant(PDO $platform): ?array
{
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if (!is_string($auth) || !preg_match('/^Bearer ([a-f0-9]{64})$/D', $auth, $m)) return null;
    return queryOne($platform, 'SELECT t.* FROM platform_api_keys k JOIN tenants t ON t.id=k.tenant_id WHERE k.key_hash=?',
        [hash('sha256', $m[1])]);
}

function rotateManagedApiKey(PDO $platform, PDO $hotel, array $tenant, int $actor, bool $revoke): ?string
{
    return atomic($platform, function () use ($platform,$hotel,$tenant,$actor,$revoke): ?string {
        $key = rotateApiKey($hotel, $actor, $revoke);
        executeSql($platform, 'DELETE FROM platform_api_keys WHERE tenant_id=?', [$tenant['id']]);
        if ($key !== null) executeSql($platform, 'INSERT INTO platform_api_keys(key_hash,tenant_id) VALUES (?,?)',
            [hash('sha256', $key),$tenant['id']]);
        return $key;
    });
}

function tenantSubscription(PDO $platform, string $id): ?array
{
    return queryOne($platform, 'SELECT s.*,p.title AS plan_title,p.features,p.active AS plan_active
        FROM platform_subscriptions s JOIN platform_plans p ON p.slug=s.plan_slug WHERE s.tenant_id=?', [$id]);
}

function publicPlans(PDO $platform): array
{
    return queryRows($platform, 'SELECT * FROM platform_plans WHERE is_public=1 AND active=1 ORDER BY sort_order');
}

function tenantOperational(PDO $platform, array $tenant): bool
{
    return $tenant['status'] === 'active' && (tenantSubscription($platform, $tenant['id'])['status'] ?? '') === 'active';
}

function createManagedUser(PDO $platform, PDO $hotel, array $tenant, array $data, ?int $actor, bool $first = false): int
{
    $email = userEmail($data['email'] ?? '');
    return atomic($platform, function () use ($platform,$hotel,$tenant,$data,$actor,$first,$email): int {
        if (queryOne($platform, 'SELECT user_id FROM platform_accounts WHERE email=? LIMIT 1', [$email])) {
            throw new ValidationException('Este e-mail já possui acesso à plataforma.');
        }
        $uid = createUser($hotel, $data, $actor, $first);
        executeSql($platform, 'INSERT INTO platform_accounts(tenant_id,user_id,email) VALUES (?,?,?)', [$tenant['id'],$uid,$email]);
        return $uid;
    });
}

function matchingTenantAccounts(PDO $platform, string $email, string $password, string $remote): array
{
    $matches = [];
    if (strlen($email) > 254 || strlen($password) > 72 || !filter_var($email, FILTER_VALIDATE_EMAIL)) return [];
    $rows = queryRows($platform, 'SELECT t.*,a.user_id FROM platform_accounts a JOIN tenants t ON t.id=a.tenant_id
        WHERE a.email=? LIMIT 50', [strtolower(trim($email))]);
    foreach ($rows as $tenant) {
        if (!tenantDatabaseExists($tenant, $platform)) continue;
        $hotel = tenantDatabase($tenant);
        $user = queryOne($hotel, 'SELECT * FROM users WHERE id=? AND email=? AND active=1', [$tenant['user_id'], strtolower(trim($email))]);
        if (!$user || !password_verify($password, $user['password_hash'])) continue;
        $verified = authenticate($hotel, $email, $password, $remote);
        if ($verified && (int) $verified['id'] === (int) $tenant['user_id']) {
            $matches[] = ['tenant'=>$tenant,'user_id'=>(int) $verified['id']];
        }
    }
    return $matches;
}

function changeSubscription(PDO $platform, string $tenantId, string $action, int $actor): void
{
    atomic($platform, function () use ($platform,$tenantId,$action,$actor): void {
        $tenant = queryOne($platform, 'SELECT * FROM tenants WHERE id=?', [$tenantId]);
        $sub = tenantSubscription($platform, $tenantId);
        if (!$tenant || !$sub) throw new ValidationException('Cadastro não encontrado.');
        $next = match ($action) {
            'approve' => in_array($sub['status'], ['pending_activation','rejected'], true) && (int) $sub['plan_active'] === 1 ? 'active' : null,
            'reject' => $sub['status'] === 'pending_activation' ? 'rejected' : null,
            'suspend' => $sub['status'] === 'active' ? 'suspended' : null,
            'reactivate' => $sub['status'] === 'suspended' ? 'active' : null,
            default => null
        };
        if ($next === null) throw new ValidationException('Alteração de assinatura indisponível.');
        executeSql($platform, 'UPDATE platform_subscriptions SET status=?,activated_at=CASE WHEN ?=\'active\'
            THEN COALESCE(activated_at,?) ELSE activated_at END WHERE tenant_id=?', [$next,$next,utcNow(),$tenantId]);
        executeSql($platform, 'UPDATE tenants SET status=? WHERE id=?', [$next === 'suspended' ? 'suspended' : 'active',$tenantId]);
        platformAudit($platform, $actor, 'subscription.' . $action, $tenant['slug']);
    });
}

function savePlatformPlan(PDO $platform, array $data, int $actor): void
{
    $slug = is_string($data['plan_slug'] ?? null) ? $data['plan_slug'] : '';
    $title = inputText($data['title'] ?? '', 80);
    $description = inputText($data['description'] ?? '', 240);
    $raw = is_string($data['price'] ?? null) ? trim($data['price']) : '';
    $price = $raw === '' ? null : decimalScaled($raw, 999999999);
    atomic($platform, function () use ($platform,$slug,$title,$description,$price,$data,$actor): void {
        if (!queryOne($platform, 'SELECT slug FROM platform_plans WHERE slug=? AND is_public=1', [$slug])) {
            throw new ValidationException('Plano não encontrado.');
        }
        executeSql($platform, 'UPDATE platform_plans SET title=?,description=?,price_cents=?,active=? WHERE slug=?',
            [$title,$description,$price,isset($data['active']) ? 1 : 0,$slug]);
        platformAudit($platform, $actor, 'plan.update', $slug);
    });
}

function platformTenant(PDO $db, string $slug): ?array
{
    if (!preg_match('/^[a-z0-9][a-z0-9-]{1,38}[a-z0-9]$/D', $slug)) return null;
    return queryOne($db, 'SELECT * FROM tenants WHERE slug=?', [$slug]);
}

function activateTenant(array $tenant, ?PDO $platform = null): PDO
{
    $platform ??= platformDatabase();
    $subscription = tenantSubscription($platform, $tenant['id']);
    if ($tenant['status'] !== 'active' || ($subscription['status'] ?? '') !== 'active' || !tenantDatabaseExists($tenant, $platform)) {
        throw new RuntimeException('Empresa indisponível.');
    }
    $tenant['features'] = $subscription['features'];
    TenantContext::set($tenant);
    return tenantDatabase($tenant);
}

function platformAudit(PDO $db, ?int $actor, string $action, string $target): void
{
    executeSql($db, 'INSERT INTO platform_audit(actor,action,target,created_at) VALUES (?,?,?,?)',
        [$actor,$action,$target,utcNow()]);
}

function platformRate(PDO $db, string $bucket, string $remote, int $limit): void
{
    $key = hash('sha256', $remote);
    atomic($db, function () use ($db,$bucket,$key,$limit): void {
        $now = time();
        executeSql($db, 'DELETE FROM platform_attempts WHERE since<=?', [$now - 900]);
        $row = queryOne($db, 'SELECT attempts FROM platform_attempts WHERE bucket=? AND key_hash=?', [$bucket,$key]);
        if ($row && (int) $row['attempts'] >= $limit) throw new ValidationException('Muitas tentativas. Aguarde 15 minutos.');
        if ($row) {
            executeSql($db, 'UPDATE platform_attempts SET attempts=attempts+1 WHERE bucket=? AND key_hash=?', [$bucket,$key]);
        } else {
            executeSql($db, 'INSERT INTO platform_attempts(bucket,key_hash,attempts,since) VALUES (?,?,1,?)', [$bucket,$key,$now]);
        }
    });
}

function tenantSlug(string $name): string
{
    $name = mb_strtolower($name, 'UTF-8');
    $name = strtr($name, ['á'=>'a','à'=>'a','â'=>'a','ã'=>'a','ä'=>'a','é'=>'e','ê'=>'e','è'=>'e','í'=>'i',
        'ó'=>'o','ô'=>'o','õ'=>'o','ö'=>'o','ú'=>'u','ü'=>'u','ç'=>'c']);
    $name = trim((string) preg_replace('/[^a-z0-9]+/', '-', $name), '-');
    $name = rtrim(substr($name, 0, 32), '-');
    return strlen($name) >= 3 ? $name : 'hotel';
}

function validatedPublicUrl(string $url): string
{
    $url = rtrim(trim($url), '/') . '/';
    $parts = parse_url($url);
    if (!filter_var($url, FILTER_VALIDATE_URL) || !$parts || !isset($parts['host'], $parts['scheme']) ||
        isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment']) ||
        ($parts['scheme'] !== 'https' && !($parts['scheme'] === 'http' && in_array($parts['host'], ['localhost','127.0.0.1'], true)))) {
        throw new ValidationException('Use uma URL HTTPS pública ou HTTP em localhost.');
    }
    return $url;
}

function platformPublicUrl(PDO $db): string
{
    $url = multicashEnv('PUBLIC_URL') ?: (queryOne($db, 'SELECT public_url FROM platform_settings WHERE id=1')['public_url'] ?? '');
    if ($url !== '') return validatedPublicUrl($url);
    if (PHP_SAPI === 'cli') return 'http://localhost/multicash/';
    $host = $_SERVER['HTTP_HOST'] ?? '';
    if (!is_string($host) || !preg_match('/^[a-zA-Z0-9.-]+(?::[0-9]{1,5})?$/D', $host)) {
        throw new ValidationException('Configure a URL pública na administração da plataforma.');
    }
    $path = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    $secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    return validatedPublicUrl(($secure ? 'https' : 'http') . '://' . $host . $path . '/');
}

function provisionTenant(PDO $platform, array $data): array
{
    $name = inputText($data['hotel'] ?? '', 100);
    inputText($data['name'] ?? '', 120);
    userEmail($data['email'] ?? '');
    passwordValue($data['password'] ?? '');
    if (($data['password'] ?? null) !== ($data['confirm'] ?? null)) throw new ValidationException('As senhas não coincidem.');
    $id = bin2hex(random_bytes(16));
    $tenant = null;
    $db = null;
    $newMysqlTenant = false;
    try {
        return atomic($platform, function () use ($platform,$data,$name,$id,&$db,&$tenant,&$newMysqlTenant): array {
            $plan = queryOne($platform, 'SELECT * FROM platform_plans WHERE slug=? AND is_public=1 AND active=1',
                [is_string($data['plan'] ?? null) ? $data['plan'] : '']);
            if (!$plan) throw new ValidationException('Selecione um plano disponível.');
            $email = userEmail($data['email'] ?? '');
            if (queryOne($platform, 'SELECT user_id FROM platform_accounts WHERE email=? LIMIT 1', [$email])) {
                throw new ValidationException('Este e-mail já possui acesso à plataforma.');
            }
            do { $slug = 'cliente-' . bin2hex(random_bytes(8)); } while (platformTenant($platform, $slug));
            $tenant = ['id'=>$id,'slug'=>$slug,'name'=>$name,'status'=>'active','created_at'=>utcNow()];
            $dir = tenantStoragePath();
            if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
                throw new RuntimeException('Armazenamento de empresas indisponível.');
            }
            if (mysqlConfigured()) {
                if (tenantDatabaseExists($tenant, $platform)) throw new RuntimeException('Empresa já existe.');
                $newMysqlTenant = true;
            }
            $db = tenantDatabase($tenant, true);
            if (!mysqlConfigured()) @chmod(tenantDatabasePath($tenant), 0600);
            $uid = createUser($db, $data, null, true);
            $url = platformPublicUrl($platform);
            executeSql($db, 'UPDATE settings SET program_name=?,public_url=? WHERE id=1', [$name,rtrim($url, '/') . '/']);
            executeSql($platform, 'INSERT INTO tenants(id,slug,name,status,created_at) VALUES (?,?,?,?,?)', array_values($tenant));
            executeSql($platform, 'INSERT INTO platform_accounts(tenant_id,user_id,email) VALUES (?,?,?)', [$id,$uid,$email]);
            executeSql($platform, "INSERT INTO platform_subscriptions(tenant_id,plan_slug,price_cents_snapshot,status,created_at)
                VALUES (?,?,?,'pending_activation',?)", [$id,$plan['slug'],$plan['price_cents'],utcNow()]);
            platformAudit($platform, null, 'tenant.create', $slug);
            return $tenant;
        });
    } catch (Throwable $e) {
        $db = null;
        if ($newMysqlTenant) {
            try { mysqlRemoveNewTenant($id); } catch (Throwable $cleanup) { error_log('Multicash: limpeza de cadastro incompleto falhou.'); }
        }
        if ($tenant && !mysqlConfigured()) {
            $path = tenantDatabasePath($tenant);
            foreach ([$path,$path . '-wal',$path . '-shm',tenantStoragePath() . '/' . $id . '.key'] as $file) {
                if (is_file($file)) @unlink($file);
            }
        } elseif ($newMysqlTenant) {
            $key = tenantStoragePath() . '/' . $id . '.key';
            if (is_file($key)) @unlink($key);
        }
        throw $e;
    }
}

function createPlatformUser(PDO $db, array $data): int
{
    $name = inputText($data['name'] ?? '', 120);
    $email = userEmail($data['email'] ?? '');
    $hash = password_hash(passwordValue($data['password'] ?? ''), PASSWORD_DEFAULT);
    return atomic($db, function () use ($db,$name,$email,$hash): int {
        if (queryOne($db, 'SELECT id FROM platform_users LIMIT 1')) throw new ValidationException('Administrador da plataforma já configurado.');
        executeSql($db, 'INSERT INTO platform_users(name,email,password_hash,created_at) VALUES (?,?,?,?)', [$name,$email,$hash,utcNow()]);
        $id = (int) $db->lastInsertId();
        platformAudit($db, $id, 'platform.setup', (string) $id);
        return $id;
    });
}
