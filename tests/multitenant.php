<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__) . '/app/tenancy.php';

$root = dirname(__DIR__);
$dir = $root . '/storage/multi-test-' . bin2hex(random_bytes(8));
mkdir($dir, 0700);
mkdir($dir . '/sessions', 0700);
putenv('CASHPLUS_DB_PATH=' . $dir . '/legacy.sqlite');
putenv('CASHPLUS_PLATFORM_DB_PATH=' . $dir . '/platform.sqlite');
putenv('CASHPLUS_SESSION_PATH=' . $dir . '/sessions');
putenv('CASHPLUS_PUBLIC_URL=http://localhost/cashplus/');
$checks = 0;
$server = null;

function verifyMulti(bool $ok, string $message): void
{
    global $checks;
    if (!$ok) throw new RuntimeException($message);
    $checks++;
}

function multiHttp(string $path, string &$cookie, ?array $post = null, array $headers = [], ?array $json = null): array
{
    global $port;
    $headers[] = 'Connection: close';
    if ($cookie !== '') $headers[] = 'Cookie: ' . $cookie;
    if ($post !== null) $headers[] = 'Content-Type: application/x-www-form-urlencoded';
    if ($json !== null) $headers[] = 'Content-Type: application/json';
    $opts = ['http'=>['method'=>$post !== null || $json !== null ? 'POST' : 'GET',
        'header'=>implode("\r\n", $headers),'ignore_errors'=>true,'follow_location'=>0,'timeout'=>8]];
    if ($post !== null || $json !== null) $opts['http']['content'] = $json !== null ? json_encode($json) : http_build_query($post);
    $body = @file_get_contents('http://127.0.0.1:' . $port . '/' . ltrim($path, '/'), false, stream_context_create($opts));
    if ($body === false) throw new RuntimeException('Servidor indisponível.');
    $response = $http_response_header ?? [];
    foreach ($response as $line) if (preg_match('/^Set-Cookie:\s*([^;]+)/i', $line, $m)) $cookie = $m[1];
    preg_match('/\s(\d{3})\s/', $response[0] ?? '', $m);
    return [(int) ($m[1] ?? 0),$body,implode("\n", $response)];
}

function multiCsrf(string $html): string
{
    if (!preg_match('/name="csrf" value="([a-f0-9]{64})"/', $html, $m)) throw new RuntimeException('CSRF ausente.');
    return $m[1];
}

try {
    $legacy = connectDatabase();
    createUser($legacy, ['name'=>'Legado','email'=>'legacy@example.com','password'=>'senha-legado-123'], null, true);
    $legacyCustomer = (new Loyalty($legacy, 1))->saveCustomer(['name'=>'Cliente legado']);
    $legacyKey = rotateApiKey($legacy, 1, false);
    $legacy = null;
    $platform = platformDatabase();
    verifyMulti(platformTenant($platform, 'principal')['id'] === 'legacy', 'Legado não migrado.');
    verifyMulti(tenantSubscription($platform, 'legacy')['status'] === 'active', 'Legado perdeu acesso.');
    $admin = createPlatformUser($platform, ['name'=>'Plataforma','email'=>'platform@example.com','password'=>'senha-plataforma-123']);
    $data = ['hotel'=>'Hotel Águas','name'=>'Admin A','email'=>'admin-a@example.com','password'=>'senha-segura-123',
        'confirm'=>'senha-segura-123','plan'=>'essencial'];
    $a = provisionTenant($platform, $data);
    $b = provisionTenant($platform, array_merge($data, ['hotel'=>'Hotel Serra','email'=>'admin-b@example.com','plan'=>'completo']));
    verifyMulti($a['id'] !== $b['id'] && tenantSubscription($platform, $a['id'])['status'] === 'pending_activation', 'Cadastro não ficou pendente.');
    try { provisionTenant($platform, $data); $duplicate = false; } catch (ValidationException $e) { $duplicate = true; }
    verifyMulti($duplicate, 'E-mail duplicado foi aceito.');
    try { provisionTenant($platform, array_merge($data, ['email'=>'outro@example.com','plan'=>'inexistente'])); $badPlan = false; }
    catch (ValidationException $e) { $badPlan = true; }
    verifyMulti($badPlan, 'Plano inválido foi aceito.');
    try { activateTenant($a, $platform); $blocked = false; } catch (RuntimeException $e) { $blocked = true; }
    verifyMulti($blocked, 'Cadastro pendente abriu o ambiente.');
    changeSubscription($platform, $b['id'], 'approve', $admin);
    $dbB = activateTenant($b, $platform);
    $customerB = (new Loyalty($dbB, 1))->saveCustomer(['name'=>'Cliente B']);
    $tokenB = queryOne($dbB, 'SELECT portal_token FROM customers WHERE id=?', [$customerB])['portal_token'];
    $keyB = rotateManagedApiKey($platform, $dbB, $b, 1, false);
    $sealed = sealSecret('segredo exclusivo');
    TenantContext::set(null);
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if (!$socket) throw new RuntimeException('Porta indisponível.');
    $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
    fclose($socket);
    $server = proc_open([PHP_BINARY,'-S','127.0.0.1:' . $port,'-t',$root,$root . '/router.php'],
        [0=>['pipe','r'],1=>['file',$dir . '/server.log','a'],2=>['file',$dir . '/server.log','a']], $pipes, $root, null,
        ['bypass_shell'=>true]);
    if (!is_resource($server)) throw new RuntimeException('Servidor não iniciou.');
    fclose($pipes[0]);
    for ($i=0;$i<50;$i++) {
        $socket = @stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $errstr, 0.2);
        if ($socket) { fclose($socket); break; }
        usleep(100000);
    }
    $cookieA = $cookieB = $cookiePlatform = $cookieNew = '';
    [$status] = multiHttp('?api=balance', $cookieA, null, ['Authorization: Bearer ' . $legacyKey], ['customer_id'=>$legacyCustomer]);
    verifyMulti($status === 200, 'API legada não foi migrada.');
    [$status,$html] = multiHttp('?page=login', $cookieA);
    verifyMulti($status === 200 && !str_contains($html, 'Código do hotel') && str_contains($html, 'name="email"'), 'Login ainda pede código.');
    verifyMulti(str_contains($html, '?page=register') && str_contains($html, '?page=customer_register'), 'Links de cadastro ausentes.');
    [$status,$body,$headers] = multiHttp('?page=login', $cookieA, ['action'=>'tenant_login','csrf'=>multiCsrf($html),
        'email'=>'admin-a@example.com','password'=>'senha-segura-123']);
    verifyMulti($status === 303 && str_contains($headers, 'page=account_status'), 'Login pendente não mostra status.');
    [$status,$html] = multiHttp('?page=account_status', $cookieA);
    verifyMulti($status === 200 && str_contains($html, 'Aguardando aprovação') && str_contains($html, 'Essencial'), 'Status pendente incorreto.');
    [$status] = multiHttp('?tenant=' . $a['slug'] . '&page=customers', $cookieA);
    verifyMulti($status === 303, 'Pendente abriu painel.');
    [$status] = multiHttp('?tenant=' . $a['slug'] . '&api=balance', $cookieA, null, ['Authorization: Bearer ' . $keyB], []);
    verifyMulti($status === 303 || $status === 403, 'API pendente liberada.');
    [$status,$html] = multiHttp('?page=platform_login', $cookiePlatform);
    [$status] = multiHttp('?page=platform_login', $cookiePlatform, ['action'=>'platform_login','csrf'=>multiCsrf($html),
        'email'=>'platform@example.com','password'=>'senha-plataforma-123']);
    verifyMulti($status === 303, 'Login central falhou.');
    [$status,$html] = multiHttp('?page=platform', $cookiePlatform);
    verifyMulti($status === 200 && str_contains($html, 'Hotel Águas') && str_contains($html, 'Aprovar plano'), 'Fila de aprovação ausente.');
    [$status] = multiHttp('?page=platform', $cookieA, ['action'=>'subscription_change','csrf'=>multiCsrf((multiHttp('?page=account_status', $cookieA))[1]),
        'tenant_id'=>$a['id'],'decision'=>'approve']);
    verifyMulti($status === 403, 'Cliente aprovou a própria assinatura.');
    [$status,$html] = multiHttp('?page=platform', $cookiePlatform);
    [$status] = multiHttp('?page=platform', $cookiePlatform, ['action'=>'subscription_change','csrf'=>multiCsrf($html),
        'tenant_id'=>$a['id'],'decision'=>'approve']);
    verifyMulti($status === 303 && tenantSubscription($platform, $a['id'])['status'] === 'active', 'Aprovação falhou.');
    [$status,$html] = multiHttp('?page=account_status', $cookieA);
    verifyMulti($status === 200 && str_contains($html, 'Abrir painel'), 'Status não refletiu aprovação.');
    [$status,$html] = multiHttp('?tenant=' . $a['slug'] . '&page=dashboard', $cookieA);
    verifyMulti($status === 200 && str_contains($html, 'Dashboard'), 'Painel aprovado falhou.');
    [$status] = multiHttp('?tenant=' . $a['slug'] . '&page=notifications', $cookieA);
    verifyMulti($status === 403, 'Plano Essencial abriu notificações.');
    [$status] = multiHttp('?tenant=' . $a['slug'] . '&page=dashboard', $cookieA, ['action'=>'channels','csrf'=>multiCsrf($html)]);
    verifyMulti($status === 403, 'Ação fora do plano permitida.');
    $dbA = activateTenant($a, $platform);
    verifyMulti(tenantAllows('advanced') === false, 'Plano não aplicado ao contexto.');
    $keyA = rotateManagedApiKey($platform, $dbA, $a, 1, false);
    $customerA = (new Loyalty($dbA, 1))->saveCustomer(['name'=>'Cliente A']);
    $tokenA = queryOne($dbA, 'SELECT portal_token FROM customers WHERE id=?', [$customerA])['portal_token'];
    $dbB = activateTenant($b, $platform);
    $guest = '';
    [$status,$html] = multiHttp('?page=customer_register', $guest);
    verifyMulti($status === 200 && str_contains($html, $a['slug']) && str_contains($html, $b['slug']) &&
        !str_contains($html, 'Hotel Novo'), 'Seleção de hotéis indisponível.');
    $registrationA = '?tenant=' . $a['slug'] . '&page=customer_register';
    $registrationB = '?tenant=' . $b['slug'] . '&page=customer_register';
    [$status,$html] = multiHttp($registrationA, $guest);
    verifyMulti($status === 200 && str_contains($html, 'Hotel Águas') && str_contains($html, 'name="email_opt_in"'), 'Formulário do hotel ausente.');
    $guestCsrf = multiCsrf($html);
    $registration = ['action'=>'customer_self_register','csrf'=>$guestCsrf,'name'=>'Cliente Público',
        'email'=>'publico@example.com','phone'=>'35999991234','consent'=>'1','wa_opt_in'=>'1',
        'external_id'=>'injetado','referred_by'=>'1','category_id'=>'1'];
    [$status] = multiHttp($registrationA, $guest, array_merge($registration, ['csrf'=>'inválido']));
    verifyMulti($status === 403, 'Cadastro público aceitou CSRF inválido.');
    [$status] = multiHttp($registrationA, $guest, array_merge($registration, ['consent'=>'']));
    verifyMulti($status === 303 && !queryOne($dbA, 'SELECT id FROM customers WHERE email=?', ['publico@example.com']), 'Cadastro sem consentimento gravado.');
    [$status,$body,$headers] = multiHttp($registrationA, $guest, $registration);
    $publicCustomer = queryOne($dbA, 'SELECT * FROM customers WHERE email=?', ['publico@example.com']);
    verifyMulti($status === 303 && $publicCustomer && (int) $publicCustomer['wa_opt_in'] === 1 &&
        (int) $publicCustomer['email_opt_in'] === 0 && $publicCustomer['external_id'] === null &&
        $publicCustomer['referred_by'] === null && $publicCustomer['category_id'] === null &&
        !str_contains($body . $headers, $publicCustomer['portal_token']), 'Cadastro público gravou campos indevidos.');
    [$status,$html] = multiHttp($registrationA, $guest, array_merge($registration, ['name'=>'Alterado','email'=>'PUBLICO@example.com','email_opt_in'=>'1']));
    $unchanged = queryOne($dbA, 'SELECT * FROM customers WHERE email=?', ['publico@example.com']);
    verifyMulti($status === 303 && $unchanged['name'] === 'Cliente Público' && (int) $unchanged['email_opt_in'] === 0 &&
        (int) queryOne($dbA, 'SELECT COUNT(*) AS n FROM customers WHERE LOWER(email)=?', ['publico@example.com'])['n'] === 1,
        'Cadastro duplicado alterou dados existentes.');
    verifyMulti(!queryOne($dbB, 'SELECT id FROM customers WHERE email=?', ['publico@example.com']), 'Cadastro cruzou hotéis.');
    [$status] = multiHttp($registrationB, $guest, array_merge($registration, ['email_opt_in'=>'1']));
    verifyMulti($status === 303 && queryOne($dbB, 'SELECT id FROM customers WHERE email=?', ['publico@example.com']), 'Cadastro em outro hotel falhou.');
    activateTenant($a, $platform);
    try { openSecret($sealed); $separate = false; } catch (Throwable $e) { $separate = true; }
    verifyMulti($separate, 'Chaves de cifragem compartilhadas.');
    TenantContext::set(null);
    [$status] = multiHttp('?tenant=' . $b['slug'] . '&page=customers', $cookieA);
    verifyMulti($status === 303, 'Sessão A abriu B.');
    [$status] = multiHttp('?tenant=' . $b['slug'] . '&portal=' . $tokenA, $cookieB);
    verifyMulti($status === 404, 'Portal cruzado abriu.');
    [$status] = multiHttp('?api=balance', $cookieB, null, ['Authorization: Bearer ' . $keyB], ['customer_id'=>$customerB]);
    verifyMulti($status === 200, 'API por chave falhou.');
    [$status] = multiHttp('?api=balance', $cookieB, null, ['Authorization: Bearer ' . $keyA], ['customer_id'=>$customerA]);
    verifyMulti($status === 403, 'API bloqueou incorretamente o plano Essencial.');
    [$status] = multiHttp('?tenant=' . $b['slug'] . '&api=balance', $cookieB, null,
        ['Authorization: Bearer ' . $keyA], ['customer_id'=>$customerB]);
    verifyMulti($status === 401 || $status === 403, 'Chave A autenticou B.');
    [$status,$html] = multiHttp('?page=register&plan=gestao', $cookieNew);
    verifyMulti($status === 200 && str_contains($html, 'Plano desejado'), 'Seleção de plano ausente.');
    [$status,$body,$headers] = multiHttp('?page=register', $cookieNew, ['action'=>'tenant_register','csrf'=>multiCsrf($html)] +
        array_merge($data, ['hotel'=>'Hotel Novo','email'=>'novo@example.com','plan'=>'gestao']));
    verifyMulti($status === 303 && str_contains($headers, 'page=account_status'), 'Cadastro web não aguardou aprovação.');
    [$status,$html] = multiHttp('?page=platform', $cookiePlatform);
    [$status] = multiHttp('?page=platform', $cookiePlatform, ['action'=>'subscription_change','csrf'=>multiCsrf($html),
        'tenant_id'=>$b['id'],'decision'=>'suspend']);
    verifyMulti($status === 303 && !tenantOperational($platform, $b), 'Suspensão falhou.');
    [$status] = multiHttp('?tenant=' . $b['slug'] . '&page=dashboard', $cookieB);
    verifyMulti($status === 404, 'Hotel suspenso manteve painel.');
    [$status] = multiHttp($registrationB, $guest, $registration);
    verifyMulti($status === 404, 'Hotel suspenso aceitou cadastro público.');
    [$status] = multiHttp('?api=balance', $cookieB, null, ['Authorization: Bearer ' . $keyB], ['customer_id'=>$customerB]);
    verifyMulti($status === 403, 'API suspensa ativa.');
    $worker = proc_open([PHP_BINARY,$root . '/bin/worker.php','--queue-only'], [1=>['pipe','w'],2=>['pipe','w']], $pipes, $root);
    $out = stream_get_contents($pipes[1]); stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]);
    $result = json_decode($out, true)['tenants'] ?? [];
    verifyMulti(proc_close($worker) === 0 && isset($result[$a['slug']]) && !isset($result[$b['slug']]), 'Worker não respeitou assinatura.');
    echo "Multitenant, $checks verificações aprovadas.\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Multitenant falhou: ' . $e->getMessage() . PHP_EOL);
    $checks = -1;
} finally {
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    unset($dbA,$dbB,$platform,$legacy);
    if (is_dir($dir)) {
        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            if ($item->isDir()) @rmdir($item->getPathname()); else @unlink($item->getPathname());
        }
        @rmdir($dir);
    }
}
exit($checks < 0 ? 1 : 0);
