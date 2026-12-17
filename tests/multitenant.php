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
    executeSql($legacy, "INSERT INTO commercial_requests(name,hotel,email,phone,created_at) VALUES (?,?,?,?,?)",
        ['Contato antigo','Hotel antigo','contato@example.com','',utcNow()]);
    $legacyCustomer = (new Loyalty($legacy, 1))->saveCustomer(['name'=>'Cliente legado']);
    $legacyKey = rotateApiKey($legacy, 1, false);
    $legacy = null;
    $platform = platformDatabase();
    verifyMulti(platformTenant($platform, 'principal')['id'] === 'legacy', 'Migração do hotel legado falhou.');
    verifyMulti(queryOne($platform, "SELECT id FROM commercial_requests WHERE email='contato@example.com'") !== null,
        'Solicitação comercial antiga não foi preservada.');
    $data = ['hotel'=>'Hotel Águas','name'=>'Admin','email'=>'admin@example.com','password'=>'senha-segura-123','confirm'=>'senha-segura-123'];
    $a = provisionTenant($platform, $data);
    $b = provisionTenant($platform, array_merge($data, ['hotel'=>'Hotel Serra']));
    verifyMulti($a['slug'] === 'hotel-aguas' && $b['slug'] === 'hotel-serra' && $a['id'] !== $b['id'], 'Códigos inválidos.');
    $long = array_merge($data, ['hotel'=>'Hotel Fazenda das Montanhas Muito Longo']);
    $longA = provisionTenant($platform, $long);
    $longB = provisionTenant($platform, $long);
    verifyMulti($longA['slug'] !== $longB['slug'] && platformTenant($platform, $longB['slug']) !== null,
        'Código duplicado longo não pode ser localizado.');
    $dbA = activateTenant($a);
    $serviceA = new Loyalty($dbA, 1);
    $customerA = $serviceA->saveCustomer(['name'=>'Cliente A','email'=>'cliente-a@example.com']);
    $tokenA = queryOne($dbA, 'SELECT portal_token FROM customers WHERE id=?', [$customerA])['portal_token'];
    $keyA = rotateApiKey($dbA, 1, false);
    $sealed = sealSecret('segredo exclusivo');
    $dbB = activateTenant($b);
    $keyB = rotateApiKey($dbB, 1, false);
    verifyMulti(!queryOne($dbB, 'SELECT id FROM customers WHERE id=?', [$customerA]), 'Cliente vazou para outro hotel.');
    verifyMulti(authenticate($dbB, 'admin@example.com', 'senha-segura-123', 'test') !== null, 'E-mail igual em hotéis distintos falhou.');
    try { openSecret($sealed); $decryptFailed = false; } catch (Throwable $e) { $decryptFailed = true; }
    verifyMulti($decryptFailed, 'Chaves de criptografia compartilhadas.');
    TenantContext::set($a);
    verifyMulti(openSecret($sealed) === 'segredo exclusivo', 'Chave do hotel não recuperou o segredo.');
    verifyMulti(str_contains(tenantPortalUrl('http://localhost/cashplus/', $tokenA), 'tenant=hotel-aguas'), 'Link sem hotel.');
    TenantContext::set(null);
    createPlatformUser($platform, ['name'=>'Plataforma','email'=>'platform@example.com','password'=>'senha-plataforma-123']);
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if (!$socket) throw new RuntimeException('Porta indisponível.');
    $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
    fclose($socket);
    $server = proc_open([PHP_BINARY,'-S','127.0.0.1:' . $port,'-t',$root,$root . '/router.php'],
        [0=>['pipe','r'],1=>['file',$dir . '/server.log','a'],2=>['file',$dir . '/server.log','a']], $pipes, $root, null,
        ['bypass_shell'=>true]);
    if (!is_resource($server)) throw new RuntimeException('Servidor não iniciou.');
    fclose($pipes[0]);
    for ($i=0; $i<50; $i++) {
        $socket = @stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $errstr, 0.2);
        if ($socket) { fclose($socket); break; }
        usleep(100000);
    }
    $cookieA = $cookieB = $cookiePlatform = $cookieNew = '';
    [$status,$body] = multiHttp('?api=balance', $cookieA, null, ['Authorization: Bearer ' . $legacyKey],
        ['customer_id'=>$legacyCustomer]);
    verifyMulti($status === 200, 'Integração legada sem código deixou de funcionar.');
    [$status,$html] = multiHttp('?page=login', $cookieA);
    verifyMulti($status === 200 && str_contains($html, 'Código do hotel'), 'Login sem código.');
    [$status] = multiHttp('?page=login', $cookieA, ['action'=>'tenant_login','csrf'=>multiCsrf($html),
        'slug'=>$a['slug'],'email'=>'admin@example.com','password'=>'senha-segura-123']);
    verifyMulti($status === 303, 'Login A falhou.');
    [$status,$html] = multiHttp('?tenant=' . $a['slug'] . '&page=customers', $cookieA);
    verifyMulti($status === 200 && str_contains($html, 'Cliente A'), 'Painel A indisponível.');
    [$status,$html,$headers] = multiHttp('?tenant=' . $b['slug'] . '&page=customers', $cookieA);
    verifyMulti($status === 303 && str_contains($headers, 'page=login'), 'Sessão A abriu painel B.');
    [$status,$html] = multiHttp('?page=login', $cookieB);
    [$status] = multiHttp('?page=login', $cookieB, ['action'=>'tenant_login','csrf'=>multiCsrf($html),
        'slug'=>$b['slug'],'email'=>'admin@example.com','password'=>'senha-segura-123']);
    verifyMulti($status === 303, 'Login B falhou.');
    [$status,$html] = multiHttp('?tenant=' . $b['slug'] . '&page=customers', $cookieB);
    verifyMulti($status === 200 && !str_contains($html, 'Cliente A'), 'Dados A visíveis em B.');
    [$status] = multiHttp('?tenant=' . $b['slug'] . '&portal=' . $tokenA, $cookieB);
    verifyMulti($status === 404, 'Portal A abriu em B.');
    [$status] = multiHttp('?tenant=' . $a['slug'] . '&portal=' . $tokenA, $cookieA);
    verifyMulti($status === 200, 'Portal A indisponível.');
    [$status] = multiHttp('?tenant=' . $b['slug'] . '&api=balance', $cookieB, null,
        ['Authorization: Bearer ' . $keyA], ['customer_id'=>$customerA]);
    verifyMulti($status === 401, 'Chave A autenticou API B.');
    [$status] = multiHttp('?tenant=' . $b['slug'] . '&api=balance', $cookieB, null,
        ['Authorization: Bearer ' . $keyB], ['customer_id'=>$customerA]);
    verifyMulti($status === 422, 'API B encontrou cliente A.');
    [$status] = multiHttp('?tenant=inexistente&api=balance', $cookieA, null, [], []);
    verifyMulti($status === 404, 'API aceitou hotel inexistente.');
    [$status,$html] = multiHttp('?page=register', $cookieNew);
    [$status,$body,$headers] = multiHttp('?page=register', $cookieNew, ['action'=>'tenant_register','csrf'=>multiCsrf($html)] +
        array_merge($data, ['hotel'=>'Hotel Novo']));
    verifyMulti($status === 303 && str_contains($headers, 'tenant=hotel-novo'), 'Cadastro web falhou.');
    [$status,$html] = multiHttp('?tenant=hotel-novo&page=dashboard', $cookieNew);
    verifyMulti($status === 200 && str_contains($html, 'Dashboard'), 'Sessão do novo hotel falhou.');
    [$status] = multiHttp('?page=platform', $cookieB, ['action'=>'tenant_status','csrf'=>multiCsrf($html),'tenant_id'=>$a['id']]);
    verifyMulti($status === 403, 'Administrador do hotel alterou a plataforma.');
    [$status,$html] = multiHttp('?page=platform_login', $cookiePlatform);
    [$status] = multiHttp('?page=platform_login', $cookiePlatform, ['action'=>'platform_login','csrf'=>multiCsrf($html),
        'email'=>'platform@example.com','password'=>'senha-plataforma-123']);
    verifyMulti($status === 303, 'Login da plataforma falhou.');
    [$status,$html] = multiHttp('?page=platform', $cookiePlatform);
    verifyMulti($status === 200 && str_contains($html, $b['slug']), 'Gestão de hotéis indisponível.');
    [$status] = multiHttp('?page=platform', $cookiePlatform, ['action'=>'tenant_status','csrf'=>multiCsrf($html),'tenant_id'=>$b['id']]);
    verifyMulti($status === 303, 'Suspensão falhou.');
    [$status] = multiHttp('?tenant=' . $b['slug'] . '&page=dashboard', $cookieB);
    verifyMulti($status === 404, 'Hotel suspenso manteve acesso.');
    [$status] = multiHttp('?tenant=' . $b['slug'] . '&api=balance', $cookieB, null,
        ['Authorization: Bearer ' . $keyB], ['customer_id'=>1]);
    verifyMulti($status === 404, 'API de hotel suspenso ativa.');
    $worker = proc_open([PHP_BINARY,$root . '/bin/worker.php','--queue-only'], [1=>['pipe','w'],2=>['pipe','w']], $pipes, $root);
    $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]);
    verifyMulti(proc_close($worker) === 0 && isset(json_decode($out, true)['tenants'][$a['slug']]) &&
        !isset(json_decode($out, true)['tenants'][$b['slug']]), 'Worker não isolou hotéis ativos.');
    echo "Multitenant, $checks verificações aprovadas.\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Multitenant falhou: ' . $e->getMessage() . PHP_EOL);
    $checks = -1;
} finally {
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    unset($dbA,$dbB,$serviceA,$platform,$legacy);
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
