<?php
declare(strict_types=1);

function saveMetaConnectSettings(PDO $db, array $data, int $actor): void
{
    $app = inputText($data['wa_app_id'] ?? '', 40);
    $config = inputText($data['wa_config_id'] ?? '', 40);
    $version = inputText($data['wa_version'] ?? '', 10);
    $secret = inputText($data['wa_app_secret'] ?? '', 256, false);
    if (!ctype_digit($app) || !ctype_digit($config) || !preg_match('/^v\d{1,3}\.\d{1,2}$/D', $version)) {
        throw new ValidationException('Informe IDs numéricos e uma versão Graph válida.');
    }
    atomic($db, function () use ($db,$app,$config,$version,$secret,$actor): void {
        executeSql($db, 'UPDATE settings SET wa_app_id=?,wa_config_id=?,wa_version=? WHERE id=1', [$app,$config,$version]);
        if ($secret !== '') executeSql($db, 'UPDATE settings SET wa_app_secret=? WHERE id=1', [sealSecret($secret)]);
        auditEvent($db, $actor, 'whatsapp.connect_settings');
    });
}

function metaConnectRequest(string $url, ?string $bearer = null): array
{
    $curl = curl_init($url);
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER=>true, CURLOPT_TIMEOUT=>30, CURLOPT_CONNECTTIMEOUT=>10,
        CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2, CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_HTTPHEADER=>$bearer === null ? [] : ['Authorization: Bearer ' . $bearer]]);
    $body = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);
    $result = is_string($body) ? json_decode($body, true) : null;
    if ($status < 200 || $status >= 300 || !is_array($result)) {
        throw new ValidationException('A Meta não confirmou a conexão. Confira a configuração e tente novamente.');
    }
    return $result;
}

function metaExchangeConnection(array $settings, array $data, ?callable $request = null): array
{
    $app = (string) $settings['wa_app_id'];
    $version = (string) $settings['wa_version'];
    $secret = openSecret((string) $settings['wa_app_secret']);
    $code = inputText($data['code'] ?? '', 2048);
    $waba = inputText($data['waba_id'] ?? '', 40);
    $phone = inputText($data['phone_id'] ?? '', 40);
    if (!ctype_digit($app) || !preg_match('/^v\d{1,3}\.\d{1,2}$/D', $version) ||
        $secret === '' || !ctype_digit($waba) || !ctype_digit($phone)) {
        throw new ValidationException('Configuração ou retorno da Meta inválido.');
    }
    $request ??= 'metaConnectRequest';
    $base = 'https://graph.facebook.com/' . $version . '/';
    $tokenResult = $request($base . 'oauth/access_token?' . http_build_query([
        'client_id'=>$app,'client_secret'=>$secret,'code'=>$code], '', '&', PHP_QUERY_RFC3986));
    $token = $tokenResult['access_token'] ?? '';
    if (!is_string($token) || $token === '' || strlen($token) > 4096) {
        throw new ValidationException('A Meta não retornou um token válido.');
    }
    $debug = $request($base . 'debug_token?' . http_build_query(['input_token'=>$token], '', '&', PHP_QUERY_RFC3986), $app . '|' . $secret);
    $info = $debug['data'] ?? [];
    $scopes = $info['scopes'] ?? [];
    if (empty($info['is_valid']) || (string) ($info['app_id'] ?? '') !== $app ||
        !in_array('whatsapp_business_management', $scopes, true) || !in_array('whatsapp_business_messaging', $scopes, true)) {
        throw new ValidationException('O token não possui as permissões necessárias para WhatsApp.');
    }
    $numbers = $request($base . $waba . '/phone_numbers?fields=id&limit=100', $token);
    if (!in_array($phone, array_map(static fn($n) => (string) ($n['id'] ?? ''), $numbers['data'] ?? []), true)) {
        throw new ValidationException('O número informado não pertence à conta autorizada.');
    }
    return [$waba,$phone,$token];
}

function completeMetaConnection(PDO $db, array $data, int $actor): void
{
    $settings = queryOne($db, 'SELECT * FROM settings WHERE id=1');
    [$waba,$phone,$token] = metaExchangeConnection($settings, $data);
    atomic($db, function () use ($db,$settings,$waba,$phone,$token,$actor): void {
        $current = queryOne($db, 'SELECT * FROM settings WHERE id=1');
        if ($current['wa_app_id'] !== $settings['wa_app_id'] || $current['wa_app_secret'] !== $settings['wa_app_secret'] ||
            $current['wa_version'] !== $settings['wa_version']) {
            throw new ValidationException('A configuração mudou. Reinicie a conexão.');
        }
        executeSql($db, 'UPDATE settings SET wa_waba_id=?,wa_phone_id=?,wa_secret=? WHERE id=1', [$waba,$phone,sealSecret($token)]);
        executeSql($db, "UPDATE notification_templates SET enabled=0,status='draft' WHERE channel='whatsapp'");
        auditEvent($db, $actor, 'whatsapp.connected');
    });
}

function renderWhatsAppConnect(array $settings): void
{
    titleBlock('Conectar WhatsApp', 'Entre com a conta empresarial pela conexão oficial da Meta.');
    echo '<section class="panel narrow"><h2>Configuração do aplicativo Meta</h2>';
    formStart('meta_connect_settings', 'whatsapp_connect');
    field('wa_app_id', 'ID do aplicativo Meta', $settings['wa_app_id'], 'text', ['required'=>true,'inputmode'=>'numeric']);
    field('wa_config_id', 'ID da configuração de login', $settings['wa_config_id'], 'text', ['required'=>true,'inputmode'=>'numeric']);
    field('wa_version', 'Versão Graph', $settings['wa_version'], 'text', ['required'=>true,'placeholder'=>'vXX.X']);
    field('wa_app_secret', 'Segredo do aplicativo', '', 'password', ['autocomplete'=>'new-password']);
    echo '<p class="muted">O segredo fica protegido no servidor. Deixe em branco para manter o atual.</p>';
    button('Salvar configuração');
    formEnd();
    echo '</section><section class="panel narrow"><h2>Conta WhatsApp Business</h2>';
    echo '<p class="muted">' . ($settings['wa_secret'] !== '' ? 'Há credenciais de envio cadastradas.' : 'Nenhuma credencial de envio cadastrada.') . '</p>';
    if ($settings['wa_app_id'] !== '' && $settings['wa_config_id'] !== '' && $settings['wa_app_secret'] !== '' && $settings['wa_version'] !== '') {
        formStart('meta_connect_complete', 'whatsapp_connect');
        hiddenField('code', '');
        hiddenField('waba_id', '');
        hiddenField('phone_id', '');
        echo '<div' . attrs(['data-meta-connect'=>true,'data-app-id'=>$settings['wa_app_id'],
            'data-config-id'=>$settings['wa_config_id'],'data-version'=>$settings['wa_version']]) . '>';
        echo '<button type="button" data-meta-login>Entrar com a Meta</button><p role="status" data-meta-status></p></div>';
        formEnd();
        echo '<script src="assets/meta-connect.js" defer></script>';
    }
    echo '<p class="muted">O aplicativo precisa estar habilitado para WhatsApp Embedded Signup e com domínio HTTPS autorizado. Após conectar, confira o número na Meta e sincronize os modelos em Notificações.</p>';
    linkButton('notifications', 'Configurar notificações', null, [], 'secondary');
    echo '</section>';
}
