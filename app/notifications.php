<?php
declare(strict_types=1);

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/validation.php';

const NOTICE_EVENTS = [
    'credit' => 'Cashback creditado',
    'redeem' => 'Cashback utilizado',
    'survey' => 'Pesquisa após checkout',
    'prearrival' => 'Antes da chegada',
    'reactivation' => 'Cliente inativo',
    'draw' => 'Resultado de sorteio',
    'campaign' => 'Campanha',
    'reward' => 'Voucher de prêmio',
    'referral' => 'Bônus de indicação',
];
const NOTICE_TOKENS = ['nome','valor','saldo','portal','pesquisa','estadia','premio','mensagem','voucher','chegada','reserva'];

function notificationVars(array $settings, array $customer, int $balance, array $extra = []): array
{
    $portal = tenantPortalUrl($settings['public_url'], $customer['portal_token']);
    return array_merge([
        'nome' => $customer['name'], 'saldo' => brMoney($balance), 'portal' => $portal,
        'valor' => '', 'pesquisa' => '', 'estadia' => '', 'premio' => '', 'mensagem' => '', 'voucher' => '',
        'chegada' => '', 'reserva' => '',
    ], isset($extra['stay_id']) ? ['pesquisa' => $portal . '&survey=' . (int) $extra['stay_id']] : [], $extra);
}

function validateTemplate(string $body): void
{
    preg_match_all('/\{([^{}]+)\}/', $body, $matches);
    foreach ($matches[1] as $token) {
        if (!in_array($token, NOTICE_TOKENS, true)) {
            throw new ValidationException('Variável de mensagem desconhecida: ' . $token);
        }
    }
    if (str_contains(preg_replace('/\{[^{}]+\}/', '', $body), '{') ||
        str_contains(preg_replace('/\{[^{}]+\}/', '', $body), '}')) {
        throw new ValidationException('Variáveis devem usar uma única dupla de chaves.');
    }
}

function renderNotice(string $body, array $vars): string
{
    return preg_replace_callback('/\{([^{}]+)\}/', fn($m) => (string) ($vars[$m[1]] ?? ''), $body);
}

function whatsappFormat(string $body, array $vars = []): array
{
    validateTemplate($body);
    $parameters = [];
    $text = preg_replace_callback('/\{([^{}]+)\}/', function ($m) use (&$parameters, $vars) {
        $parameters[] = preg_replace('/\s+/u', ' ', (string) ($vars[$m[1]] ?? 'Exemplo'));
        return '{{' . count($parameters) . '}}';
    }, $body);
    return [$text, $parameters];
}

function queueNotification(PDO $db, string $event, string $key, array $customer, array $vars, ?string $available = null): void
{
    if (!tenantNoticeAllowed($event)) return;
    foreach (queryRows($db, 'SELECT * FROM notification_templates WHERE event=? AND enabled=1', [$event]) as $template) {
        $channel = $template['channel'];
        if ($event === 'prearrival' && queryOne($db, "SELECT id FROM outbox WHERE event_key LIKE ? AND channel=? AND status='sent'",
            [$vars['prearrival_prefix'] . '%',$channel])) continue;
        $recipient = $channel === 'email' ? ($customer['email'] ?? '') : ($customer['phone'] ?? '');
        $valid = $channel === 'email' ? filter_var($recipient, FILTER_VALIDATE_EMAIL) :
            (bool) preg_match('/^55\d{10,11}$/D', (string) $recipient);
        $consent = (bool) ($customer[$channel === 'email' ? 'email_opt_in' : 'wa_opt_in'] ?? false);
        [$waBody,$parameters] = whatsappFormat($template['body'], $vars);
        $payload = [
            'subject' => renderNotice($template['subject'], $vars),
            'body' => renderNotice($template['body'], $vars),
            'template_name' => $template['template_name'], 'language' => $template['language'],
            'template_body' => $template['body'], 'wa_body' => $waBody, 'parameters' => $parameters, 'event' => $event
        ];
        if ($event === 'prearrival') {
            $payload['reservation_id'] = $vars['reservation_id'];
            $payload['reservation_revision'] = $vars['reservation_revision'];
        }
        $status = !$consent ? 'skipped' : ($valid ? 'pending' : 'failed');
        $error = !$consent ? 'Canal sem autorização do cliente.' : ($valid ? null : 'Contato ausente ou inválido.');
        executeSql($db, 'INSERT OR IGNORE INTO outbox
            (customer_id,event_key,channel,recipient,payload,available_at,status,last_error) VALUES (?,?,?,?,?,?,?,?)',
            [$customer['id'],$key,$channel,$consent ? (string) $recipient : '',json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                $available ?? utcNow(),$status,$error]);
        if ($event === 'prearrival' && $status === 'pending') {
            executeSql($db, "UPDATE outbox SET recipient=?,payload=?,available_at=?,status='pending',attempts=0,last_error=NULL,lease_until=NULL
                WHERE event_key=? AND channel=? AND status IN ('skipped','failed') AND
                (attempts=0 OR last_error IN ('Contato alterado.','Autorização removida antes do envio.'))",
                [(string) $recipient,json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),$available ?? utcNow(),$key,$channel]);
        }
    }
}

function secretKey(): string
{
    return loadSecretKey(tenantKeyPath());
}

function loadSecretKey(?string $tenantPath, bool $create = true): string
{
    $provided = $tenantPath === null ? multicashEnv('SECRET_KEY') : false;
    if ($provided !== false && $provided !== '') {
        $key = base64_decode($provided, true);
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            throw new RuntimeException('Chave de proteção inválida.');
        }
        return $key;
    }
    $path = $tenantPath ?? dirname(__DIR__) . '/storage/secret.key';
    if ($create && !is_file($path)) {
        $handle = @fopen($path, 'x');
        if ($handle !== false) {
            $key = random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
            fwrite($handle, base64_encode($key));
            fclose($handle);
            @chmod($path, 0600);
        }
    }
    $key = base64_decode(trim((string) @file_get_contents($path)), true);
    if ($key === false || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
        throw new RuntimeException('Não foi possível carregar a chave de proteção.');
    }
    return $key;
}

function sealSecret(string $value, ?string $key = null): string
{
    if ($value === '') {
        return '';
    }
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    return base64_encode($nonce . sodium_crypto_secretbox($value, $nonce, $key ?? secretKey()));
}

function openSecret(string $value, ?string $key = null): string
{
    if ($value === '') {
        return '';
    }
    $raw = base64_decode($value, true);
    if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
        throw new RuntimeException('Segredo inválido.');
    }
    $plain = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
        substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $key ?? secretKey());
    if ($plain === false) {
        throw new RuntimeException('Não foi possível abrir o segredo.');
    }
    return $plain;
}

function graphRequest(array $settings, string $path, ?array $body = null): array
{
    if (!preg_match('/^v\d{1,3}\.\d{1,2}$/D', $settings['wa_version']) || $settings['wa_secret'] === '') {
        throw new RuntimeException('Configure a versão e o token da API WhatsApp.');
    }
    $token = openSecret($settings['wa_secret']);
    $curl = curl_init('https://graph.facebook.com/' . $settings['wa_version'] . '/' . $path);
    $headers = ['Authorization: Bearer ' . $token, 'Content-Type: application/json'];
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_HTTPHEADER => $headers, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_FOLLOWLOCATION => false,
    ]);
    if ($body !== null) {
        curl_setopt($curl, CURLOPT_POST, true);
        curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }
    $response = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);
    if ($response === false || $status < 200 || $status >= 300) {
        throw new RuntimeException('Falha na API WhatsApp (HTTP ' . $status . ').');
    }
    $decoded = json_decode($response, true);
    if (!is_array($decoded)) {
        throw new RuntimeException('Resposta inválida da API WhatsApp.');
    }
    return $decoded;
}

function metaTemplateStatus(array $settings, string $name, string $language, string $body): string
{
    if (!preg_match('/^\d+$/D', $settings['wa_waba_id']) || !preg_match('/^[a-z0-9_]+$/D', $name)) {
        throw new RuntimeException('Configure o WABA e o nome do modelo.');
    }
    [$expected] = whatsappFormat($body);
    $path = $settings['wa_waba_id'] . '/message_templates?name=' . rawurlencode($name) .
        '&fields=name,language,status,components&limit=100';
    $result = graphRequest($settings, $path);
    foreach ($result['data'] ?? [] as $item) {
        if (($item['name'] ?? '') !== $name || ($item['language'] ?? '') !== $language) {
            continue;
        }
        if (count($item['components'] ?? []) !== 1) {
            return 'mismatch';
        }
        foreach ($item['components'] ?? [] as $component) {
            if (($component['type'] ?? '') === 'BODY') {
                if (($component['text'] ?? '') !== $expected) {
                    return 'mismatch';
                }
                return strtolower((string) ($item['status'] ?? 'pending'));
            }
        }
    }
    return 'draft';
}

function submitMetaTemplate(array $settings, array $template): void
{
    if (!preg_match('/^\d+$/D', $settings['wa_waba_id']) ||
        !preg_match('/^[a-z0-9_]{1,512}$/D', $template['template_name'])) {
        throw new ValidationException('Informe o WABA e um nome de modelo válido.');
    }
    [$body,$parameters] = whatsappFormat($template['body']);
    $component = ['type' => 'BODY', 'text' => $body];
    if ($parameters) {
        $component['example'] = ['body_text' => [$parameters]];
    }
    graphRequest($settings, $settings['wa_waba_id'] . '/message_templates', [
        'name' => $template['template_name'], 'language' => $template['language'],
        'category' => in_array($template['event'], ['reactivation','draw','campaign','referral'], true) ? 'MARKETING' : 'UTILITY',
        'components' => [$component],
    ]);
}

function sendWhatsApp(array $settings, string $recipient, array $payload): void
{
    if (!preg_match('/^\d+$/D', $settings['wa_phone_id']) ||
        metaTemplateStatus($settings, $payload['template_name'], $payload['language'], $payload['template_body']) !== 'approved') {
        throw new RuntimeException('Modelo WhatsApp não aprovado ou diferente do configurado.');
    }
    $template = ['name' => $payload['template_name'], 'language' => ['code' => $payload['language']]];
    if ($payload['parameters']) {
        $template['components'] = [['type' => 'body', 'parameters' => array_map(
            fn($value) => ['type' => 'text', 'text' => $value === '' ? '—' : $value], $payload['parameters'])]];
    }
    graphRequest($settings, $settings['wa_phone_id'] . '/messages', [
        'messaging_product' => 'whatsapp', 'to' => $recipient, 'type' => 'template', 'template' => $template
    ]);
}

function smtpReply($socket, array $codes): void
{
    $line = '';
    do {
        $line = fgets($socket, 4096);
        if ($line === false || !preg_match('/^(\d{3})([ -])/', $line, $m)) {
            throw new RuntimeException('Resposta SMTP inválida.');
        }
    } while ($m[2] === '-');
    if (!in_array((int) $m[1], $codes, true)) {
        throw new RuntimeException('Servidor SMTP recusou a operação (' . $m[1] . ').');
    }
}

function smtpCommand($socket, string $command, array $codes): void
{
    if (fwrite($socket, $command . "\r\n") === false) {
        throw new RuntimeException('Falha de conexão SMTP.');
    }
    smtpReply($socket, $codes);
}

function sendEmail(array $settings, string $recipient, array $payload): void
{
    $host = $settings['smtp_host'];
    $from = $settings['mail_from'];
    if (!preg_match('/^[a-zA-Z0-9.-]+$/D', $host) || !filter_var($from, FILTER_VALIDATE_EMAIL) ||
        !filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('Configuração SMTP ou destinatário inválido.');
    }
    $context = stream_context_create(['ssl' => [
        'verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $host, 'SNI_enabled' => true,
    ]]);
    $prefix = $settings['smtp_mode'] === 'tls' ? 'tls://' : 'tcp://';
    $socket = @stream_socket_client($prefix . $host . ':' . (int) $settings['smtp_port'], $errno, $errstr, 15,
        STREAM_CLIENT_CONNECT, $context);
    if (!$socket) {
        throw new RuntimeException('Não foi possível conectar ao SMTP.');
    }
    stream_set_timeout($socket, 20);
    try {
        smtpReply($socket, [220]);
        smtpCommand($socket, 'EHLO multicash.local', [250]);
        if ($settings['smtp_mode'] === 'starttls') {
            smtpCommand($socket, 'STARTTLS', [220]);
            if (!stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                throw new RuntimeException('Falha ao proteger a conexão SMTP.');
            }
            smtpCommand($socket, 'EHLO multicash.local', [250]);
        }
        if ($settings['smtp_user'] !== '') {
            smtpCommand($socket, 'AUTH LOGIN', [334]);
            smtpCommand($socket, base64_encode($settings['smtp_user']), [334]);
            smtpCommand($socket, base64_encode(openSecret($settings['smtp_secret'])), [235]);
        }
        smtpCommand($socket, 'MAIL FROM:<' . $from . '>', [250]);
        smtpCommand($socket, 'RCPT TO:<' . $recipient . '>', [250,251]);
        smtpCommand($socket, 'DATA', [354]);
        $subject = '=?UTF-8?B?' . base64_encode(str_replace(["\r","\n"], ' ', $payload['subject'])) . '?=';
        $message = 'From: ' . $from . "\r\nTo: " . $recipient . "\r\nSubject: " . $subject .
            "\r\nDate: " . date(DATE_RFC2822) . "\r\nMessage-ID: <" . bin2hex(random_bytes(16)) . "@multicash.local>" .
            "\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" .
            chunk_split(base64_encode($payload['body']), 76, "\r\n");
        smtpCommand($socket, $message . '.', [250]);
        @fwrite($socket, "QUIT\r\n");
    } finally {
        fclose($socket);
    }
}
