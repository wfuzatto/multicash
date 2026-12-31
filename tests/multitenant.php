<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__) . '/app/tenancy.php';
require_once dirname(__DIR__) . '/app/integration_tokens.php';
require_once dirname(__DIR__) . '/app/customer_registration.php';

$root = dirname(__DIR__);
$dir = $root . '/storage/multi-test-' . bin2hex(random_bytes(8));
mkdir($dir, 0700);
mkdir($dir . '/sessions', 0700);
putenv('CASHPLUS_DB_PATH=' . $dir . '/legacy.sqlite');
putenv('CASHPLUS_PLATFORM_DB_PATH=' . $dir . '/platform.sqlite');
putenv('CASHPLUS_SESSION_PATH=' . $dir . '/sessions');
putenv('CASHPLUS_PUBLIC_URL=http://localhost/multicash/');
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
    verifyMulti($status === 200 && str_contains($html, 'Aguardando aprovação') && str_contains($html, 'Essencial'),
        'Status pendente incorreto. HTTP=' . $status . ' body=' . substr(strip_tags($html), 0, 240));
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
    verifyMulti($status === 200 && str_contains($html, 'hotel-search-input') && !str_contains($html, $a['slug']) &&
        !str_contains($html, $b['slug']) && !str_contains($html, 'Hotel Águas') && !str_contains($html, 'Hotel Serra'),
        'A página inicial expôs a lista de hotéis.');
    verifyMulti((bool) preg_match('~assets/marketing\.css\?v=\d+~', $html) &&
        (bool) preg_match('~assets/hotel-search\.js\?v=\d+~', $html), 'Recursos públicos sem versão.');
    [$status,$script] = multiHttp('assets/hotel-search.js', $guest);
    verifyMulti($status === 200 && str_contains($script, 'AbortController'), 'JavaScript da busca indisponível.');
    [$status,$body] = multiHttp('?page=hotel_search&q=Serra', $guest);
    $found = json_decode($body, true);
    verifyMulti($status === 200 && count($found['hotels']) === 1 && $found['hotels'][0]['slug'] === $b['slug'] &&
        !str_contains($body, $a['slug']), 'Busca parcial retornou hotéis indevidos.');
    [$status,$body] = multiHttp('?page=hotel_search&q=%25%25%25', $guest);
    verifyMulti($status === 200 && json_decode($body, true)['hotels'] === [], 'Busca aceitou curinga.');
    [$status,$body] = multiHttp('?page=hotel_search&q=Se', $guest);
    verifyMulti($status === 200 && json_decode($body, true)['hotels'] === [], 'Busca curta retornou hotéis.');
    [$status,$html] = multiHttp('?page=customer_register&q=Serra', $guest);
    verifyMulti($status === 200 && str_contains($html, $b['slug']) && !str_contains($html, $a['slug']), 'Busca sem JavaScript falhou.');
    $searchDb = new PDO('sqlite::memory:', null, null, [PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    $searchDb->exec('CREATE TABLE tenants(id INTEGER, slug TEXT, name TEXT, status TEXT); CREATE TABLE platform_subscriptions(tenant_id INTEGER, status TEXT)');
    for ($i=1; $i<=12; $i++) {
        $searchDb->exec("INSERT INTO tenants VALUES ($i, 'hotel-$i', 'Hotel Teste $i', 'active'); INSERT INTO platform_subscriptions VALUES ($i, 'active')");
    }
    $matches = searchPublicCustomerHotels($searchDb, 'Teste');
    verifyMulti(count($matches['hotels']) === 8 && $matches['has_more'], 'Busca não limitou os resultados.');
    $registrationA = '?tenant=' . $a['slug'] . '&page=customer_register';
    $registrationB = '?tenant=' . $b['slug'] . '&page=customer_register';
    [$status,$html] = multiHttp($registrationA, $guest);
    verifyMulti($status === 200 && str_contains($html, 'Hotel Águas') && str_contains($html, 'name="email_opt_in"'), 'Formulário do hotel ausente.');
    $guestCsrf = multiCsrf($html);
    $registration = ['action'=>'customer_self_register','csrf'=>$guestCsrf,'name'=>'Cliente Público',
        'cpf'=>'52998224725','sex'=>'feminino','email'=>'publico@example.com','phone'=>'35999991234','consent'=>'1','wa_opt_in'=>'1',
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
    [$status,$html] = multiHttp('?page=register', $guest);
    verifyMulti($status === 200 && str_contains($html, 'm-register-cards') && str_contains($html, 'aria-current="page"'), 'Cartões de cadastro ausentes.');
    foreach (['login'=>'login', 'register'=>'hotel', 'customer_register'=>'customer'] as $page => $active) {
        [$status,$html] = multiHttp('?page=' . $page, $guest);
        verifyMulti($status === 200 && str_contains($html, 'id="public-auth"') &&
            str_contains($html, 'assets/public-auth.js'), 'Página de acesso unificada ausente.');
        foreach (['login','hotel','customer'] as $pane) {
            $expected = 'data-auth-pane="' . $pane . '"' . ($pane === $active ? '>' : ' hidden>');
            verifyMulti(str_contains($html, $expected), 'Visibilidade incorreta do formulário ' . $pane . '.');
        }
        foreach (['tenant_login','tenant_register','customer_self_register'] as $action) {
            verifyMulti(str_contains($html, 'name="action" value="' . $action . '"'), 'Formulário ausente: ' . $action);
        }
    }
    [$status,$script] = multiHttp('assets/public-auth.js', $guest);
    verifyMulti($status === 200 && str_contains($script, 'history.pushState') && str_contains($script, 'data-change-hotel'),
        'JavaScript do acesso unificado indisponível.');
    [$status,$html] = multiHttp('?page=login', $cookieB);
    [$status] = multiHttp('?page=login', $cookieB, ['action'=>'tenant_login','csrf'=>multiCsrf($html),
        'email'=>'admin-b@example.com','password'=>'senha-segura-123']);
    verifyMulti($status === 303, 'Login do administrador B falhou.');
    $cookieA = '';
    [$status,$html] = multiHttp('?page=login', $cookieA);
    [$status] = multiHttp('?page=login', $cookieA, ['action'=>'tenant_login','csrf'=>multiCsrf($html),
        'email'=>'admin-a@example.com','password'=>'senha-segura-123']);
    verifyMulti($status === 303, 'Login para teste de UUID falhou.');
    [$status,$partial] = multiHttp('?tenant=' . $a['slug'] . '&page=customers', $cookieA, null,
        ['X-Multicash-Panel: 1','Accept: application/json']);
    $partialPage = json_decode($partial, true);
    verifyMulti($status === 200 && is_array($partialPage) && $partialPage['page'] === 'customers' &&
        str_contains($partialPage['html'] ?? '', 'Pesquisar clientes') && !str_contains($partial, '<!doctype html>'),
        'Resposta parcial da navegação sem recarga falhou.');
    [$status,$customers,$headers] = multiHttp('?tenant=' . $a['slug'] . '&page=customers', $cookieA);
    verifyMulti($status === 200 && str_contains($customers, '<div class="nav-group"><div class="nav-label">') &&
        !str_contains($customers, '<details class="nav-group"') &&
        str_contains($customers, 'aria-label="Menu principal"'),
        'Menu lateral original com seções visíveis ausente.');
    verifyMulti($status === 200 && preg_match('~page=customer&amp;id=([0-9a-f-]{36})~', $customers, $match) === 1,
        'Link de cliente sem UUID. HTTP ' . $status);
    $publicId = $match[1];
    verifyMulti(PublicIds::valid($publicId), 'UUID de cliente inválido.');
    [$status,$partial] = multiHttp('?tenant=' . $a['slug'] . '&page=customer&id=' . $publicId, $cookieA, null,
        ['X-Multicash-Panel: 1','Accept: application/json']);
    $partialDetail = json_decode($partial, true);
    verifyMulti($status === 200 && is_array($partialDetail) && $partialDetail['page'] === 'customer' &&
        str_contains($partialDetail['html'] ?? '', 'Ficha do cliente'), 'Ficha lateral de cliente indisponível.');
    [$status,$detail] = multiHttp('?tenant=' . $a['slug'] . '&page=customer&id=' . $publicId, $cookieA);
    verifyMulti($status === 200 && str_contains($detail, 'Ficha do cliente'), 'UUID não abriu a ficha.');
    verifyMulti(str_contains($detail, 'page=credit&amp;customer=' . $publicId), 'Crédito sem UUID de cliente.');
    [$status,$credit] = multiHttp('?tenant=' . $a['slug'] . '&page=credit&customer=' . $publicId, $cookieA);
    verifyMulti($status === 200 && str_contains($credit, 'Cliente A'), 'Crédito não selecionou o cliente.');
    [$status] = multiHttp('?tenant=' . $a['slug'] . '&page=credit&customer=' . $customerA, $cookieA);
    verifyMulti($status === 404, 'Crédito aceitou ID numérico.');
    [$status,$checkout] = multiHttp('?tenant=' . $a['slug'] . '&page=checkout&customer=' . $publicId, $cookieA);
    verifyMulti($status === 200 && str_contains($checkout, 'Checkout pelo motor de reservas') &&
        !str_contains($checkout, 'name="stay_id"'), 'Checkout manual continua disponível.');
    [$status,$again] = multiHttp('?tenant=' . $a['slug'] . '&page=customers', $cookieA);
    verifyMulti($status === 200 && str_contains($again, 'id=' . $publicId), 'UUID mudou entre requisições.');
    [$status] = multiHttp('?tenant=' . $a['slug'] . '&page=customer&id=' . $customerA, $cookieA);
    verifyMulti($status === 404, 'ID numérico público foi aceito.');
    [$status] = multiHttp('?tenant=' . $b['slug'] . '&page=customer&id=' . $publicId, $cookieB);
    verifyMulti($status === 404, 'UUID de outro hotel foi aceito.');
    [$status] = multiHttp('?tenant=' . $b['slug'] . '&page=customer&id=not-a-uuid', $cookieB);
    verifyMulti($status === 404, 'UUID inválido foi aceito.');
    PublicIds::useDatabase($platform);
    TenantContext::set($a);
    verifyMulti(PublicIds::resolve('customer', $publicId) !== null && PublicIds::resolve('rule', $publicId) === null,
        'UUID aceito para outro recurso.');
    verifyMulti(PublicIds::forRecord('customer', $customerA) !== '', 'Mapeamento indisponível.');
    TenantContext::set($b);
    verifyMulti(PublicIds::resolve('customer', $publicId) === null &&
        PublicIds::forRecord('customer', $customerB) !== $publicId, 'Mapeamento não isolado por hotel.');
    TenantContext::set(null);
    [$status,$html] = multiHttp('?tenant=' . $b['slug'] . '&page=integrations', $cookieB);
    verifyMulti($status === 200 && str_contains($html, 'Tokens de integração') && str_contains($html, '?page=integration_docs'), 'Painel de tokens ausente.');
    [$status] = multiHttp('?tenant=' . $b['slug'] . '&page=integrations', $cookieB, ['action'=>'integration_token_create',
          'csrf'=>multiCsrf($html),'token_name'=>'Desbravador','scopes'=>['customer:write','checkout:write','integration:validate']]);
    verifyMulti($status === 303, 'Criação do token falhou.');
    [$status,$html] = multiHttp('?tenant=' . $b['slug'] . '&page=integrations', $cookieB);
    verifyMulti($status === 200 && (bool) preg_match('/name="integration_token_([a-f0-9]{32})"[^>]*value="(cpint_[a-f0-9]{64})"/', $html, $match), 'Token não exibido no cartão.');
    $token = $match[2];
    $record = queryOne($platform, 'SELECT * FROM platform_integration_tokens WHERE token_hash=?', [hash('sha256',$token)]);
    verifyMulti($record && !str_contains(json_encode($record), $token), 'Token armazenado em texto aberto.');
    verifyMulti($match[1] === $record['id'] && str_contains($html, 'data-copy-integration-token') &&
        str_contains($html, 'data-toggle-integration-token') && !str_contains($html, 'data-hide-integration-token'),
        'Token fora do cartão ou controles de mostrar/ocultar duplicados.');
    $otherToken = createIntegrationToken($platform, $b['id'], 'Outra integração', ['customer:write'], $admin);
    $otherRecord = queryOne($platform, 'SELECT id FROM platform_integration_tokens WHERE token_hash=?', [hash('sha256',$otherToken)]);
    [$status,$html] = multiHttp('?tenant=' . $b['slug'] . '&page=integrations', $cookieB);
    verifyMulti(!str_contains($html, $token) && !str_contains($html, $otherToken) && str_contains($html, 'Mostrar token') &&
        str_contains($html, 'name="integration_token_' . $record['id'] . '"') &&
        str_contains($html, 'name="integration_token_' . $otherRecord['id'] . '"'), 'Campos individuais ausentes ou tokens expostos.');
    [$status,$body,$headers] = multiHttp('?tenant=' . $b['slug'] . '&page=integrations', $cookieB, [
        'action'=>'integration_token_reveal','csrf'=>multiCsrf($html),'token_id'=>$otherRecord['id']], ['Accept: application/json']);
    $result = json_decode($body, true);
    verifyMulti($status === 200 && ($result['id'] ?? '') === $otherRecord['id'] && ($result['token'] ?? '') === $otherToken &&
        str_contains(strtolower($headers), 'cache-control: no-store'), 'Exibição individual por JSON falhou.');
    [$status,$body] = multiHttp('?tenant=' . $b['slug'] . '&page=integrations', $cookieB, [
        'action'=>'integration_token_reveal','csrf'=>'invalid','token_id'=>$record['id']], ['Accept: application/json']);
    verifyMulti($status === 403 && !str_contains($body, $token), 'Exibição sem CSRF permitida.');
    $foreignToken = createIntegrationToken($platform, $a['id'], 'Outro hotel', ['customer:write'], $admin);
    $foreignRecord = queryOne($platform, 'SELECT id FROM platform_integration_tokens WHERE token_hash=?', [hash('sha256',$foreignToken)]);
    [$status,$body] = multiHttp('?tenant=' . $b['slug'] . '&page=integrations', $cookieB, [
        'action'=>'integration_token_reveal','csrf'=>multiCsrf($html),'token_id'=>$foreignRecord['id']], ['Accept: application/json']);
    verifyMulti($status !== 200 && !str_contains($body, $foreignToken), 'Exibição de token de outro hotel permitida.');
    [$status] = multiHttp('?tenant=' . $b['slug'] . '&page=integrations', $cookieB, [
        'action'=>'integration_token_reveal','csrf'=>multiCsrf($html),'token_id'=>$record['id']]);
    verifyMulti($status === 303, 'Solicitação de exibição falhou.');
    [$status,$html] = multiHttp('?tenant=' . $b['slug'] . '&page=integrations', $cookieB);
    verifyMulti($status === 200 && str_contains($html, $token), 'Token não pôde ser copiado novamente.');
    [$status,$html] = multiHttp('?tenant=' . $b['slug'] . '&page=integrations', $cookieB);
    verifyMulti(!str_contains($html, $token), 'Token exposto ao recarregar a página.');
    try { revealIntegrationToken($platform, $a['id'], $record['id']); $crossTenant = true; }
    catch (ValidationException $e) { $crossTenant = false; }
    verifyMulti(!$crossTenant, 'Token recuperado por outro hotel.');
    executeSql($platform, 'UPDATE platform_integration_tokens SET token_ciphertext=NULL WHERE id=?', [$record['id']]);
    try { revealIntegrationToken($platform, $b['id'], $record['id']); $legacyReadable = true; }
    catch (ValidationException $e) { $legacyReadable = false; }
    verifyMulti(!$legacyReadable, 'Token legado sem cifra foi recuperado.');
    executeSql($platform, 'UPDATE platform_integration_tokens SET token_ciphertext=? WHERE id=?', [$record['token_ciphertext'],$record['id']]);
    $auth = ['Authorization: Bearer ' . $token];
    $client = ['external_id'=>'desbravador:integration-test','name'=>'Cliente Integração'];
    [$status,$body] = multiHttp('api.php/validate', $guest, null, $auth, ['action'=>'customer','payload'=>$client]);
    verifyMulti($status === 200 && json_decode($body, true)['valid'] &&
        !queryOne($dbB, 'SELECT id FROM customers WHERE external_id=?', [$client['external_id']]), 'Validação gravou dados.');
    [$status,$body] = multiHttp('api.php/validate', $guest, null, $auth,
        ['action'=>'checkout','payload'=>['status'=>'wrong','total_cents'=>-1]]);
    verifyMulti($status === 200 && !json_decode($body, true)['valid'] && count(json_decode($body, true)['errors']) > 1,
        'Validação aceitou dados inválidos.');
    [$status] = multiHttp('api.php/validate', $guest, null, $auth, ['action'=>'balance','payload'=>['customer_id'=>1]]);
    verifyMulti($status === 403, 'Validação ignorou escopo da operação.');
    [$status,$body] = multiHttp('api.php/customer', $guest, null, $auth, $client);
    $clientId = json_decode($body, true)['customer_id'] ?? 0;
    verifyMulti($status === 200 && $clientId > 0 && !queryOne($dbA, 'SELECT id FROM customers WHERE external_id=?', [$client['external_id']]), 'API não isolou cliente.');
    [$status] = multiHttp('?api=customer&tenant=' . $a['slug'], $guest, null, $auth, $client);
    verifyMulti($status === 401, 'Token acessou outro hotel.');
    [$status] = multiHttp('api.php/balance', $guest, null, $auth, ['customer_id'=>$clientId]);
    verifyMulti($status === 403, 'Escopo não bloqueou saldo.');
    saveReservation($dbB, ['external_id'=>'res-test','customer_id'=>$clientId,'arrival_date'=>date('Y-m-d', time()-86400),'status'=>'checked_out']);
    $checkout = ['status'=>'checked_out','stay_id'=>'desbravador:integration-test','reservation_external_id'=>'res-test','customer_id'=>$clientId,
        'total_cents'=>100000,'stay_type'=>'Hospedagem','checkout_date'=>date('Y-m-d')];
    [$status,$body] = multiHttp('api.php/checkout', $guest, null, $auth, $checkout);
    $checkoutResult = json_decode($body, true);
    [$statusAgain,$bodyAgain] = multiHttp('api.php/checkout', $guest, null, $auth, $checkout);
    verifyMulti($status === 200 && $statusAgain === 200 && $checkoutResult['stay_id'] === json_decode($bodyAgain, true)['stay_id'], 'Checkout não idempotente.');
    executeSql($dbB, 'UPDATE customers SET email=?,email_opt_in=1 WHERE id=?', ['antes@example.com',$clientId]);
    $nestedCheckout = $checkout;
    unset($nestedCheckout['customer_id']);
    $nestedCheckout['customer'] = $client + ['email'=>'depois@example.com','email_opt_in'=>1];
    [$status,$body] = multiHttp('api.php/checkout', $guest, null, $auth, $nestedCheckout);
    $updatedCustomer = queryOne($dbB, 'SELECT email,email_opt_in FROM customers WHERE id=?', [$clientId]);
    verifyMulti($status === 200 && json_decode($body, true)['stay_id'] === $checkoutResult['stay_id'] &&
        $updatedCustomer['email'] === 'depois@example.com' && (int) $updatedCustomer['email_opt_in'] === 0,
        'Cliente aninhado não sincronizou com segurança.');
    $rpc = static fn(string $method, array $params = []) => ['jsonrpc'=>'2.0','id'=>1,'method'=>$method,'params'=>$params];
    [$status,$body] = multiHttp('mcp.php', $guest, null, $auth, $rpc('initialize', ['protocolVersion'=>'2025-11-25',
        'capabilities'=>new stdClass(),'clientInfo'=>['name'=>'teste','version'=>'1']]));
    verifyMulti($status === 200 && json_decode($body, true)['result']['protocolVersion'] === '2025-11-25', 'Inicialização MCP falhou.');
    [$status,$body] = multiHttp('mcp.php', $guest, null, $auth, $rpc('tools/list'));
    $tools = array_column(json_decode($body, true)['result']['tools'] ?? [], 'name');
    verifyMulti($status === 200 && $tools === ['multicash_customer','multicash_checkout','multicash_validate'], 'MCP expôs ferramentas sem permissão.');
    [$status,$body] = multiHttp('mcp.php', $guest, null, $auth, $rpc('tools/call',
        ['name'=>'multicash_validate','arguments'=>['action'=>'customer','payload'=>$client]]));
    verifyMulti($status === 200 && json_decode($body, true)['result']['structuredContent']['valid'], 'Validação MCP falhou.');
    [$status,$body] = multiHttp('mcp.php', $guest, null, $auth, $rpc('tools/call',
        ['name'=>'cashplus_validate','arguments'=>['action'=>'customer','payload'=>$client]]));
    verifyMulti($status === 200 && json_decode($body, true)['result']['structuredContent']['valid'],
        'Ferramenta MCP anterior deixou de funcionar.');
    [$status,$body] = multiHttp('mcp.php', $guest, null, $auth, $rpc('tools/call', ['name'=>'multicash_customer','arguments'=>$client]));
    verifyMulti($status === 200 && json_decode($body, true)['result']['structuredContent']['customer_id'] === $clientId, 'MCP não reutilizou cliente.');
    [$status,$body] = multiHttp('mcp.php', $guest, null, $auth, $rpc('tools/call', ['name'=>'multicash_balance','arguments'=>['customer_id'=>$clientId]]));
    verifyMulti($status === 200 && !empty(json_decode($body, true)['result']['isError']), 'MCP ignorou escopo.');
    [$status] = multiHttp('mcp.php', $guest, null, [...$auth,'Origin: https://evil.example'], $rpc('tools/list'));
    verifyMulti($status === 403, 'MCP aceitou origem inválida.');
    [$status,$body] = multiHttp('openapi.php', $guest);
    verifyMulti($status === 200 && isset(json_decode($body, true)['paths']['/api.php/checkout']), 'OpenAPI indisponível.');
    [$status,$html] = multiHttp('?page=integration_docs', $guest);
    verifyMulti($status === 200 && str_contains($html, 'Texto para a integração Desbravador'), 'Documentação pública ausente.');
    revokeIntegrationToken($platform, $b['id'], $record['id']);
    try { revealIntegrationToken($platform, $b['id'], $record['id']); $revokedReadable = true; }
    catch (ValidationException $e) { $revokedReadable = false; }
    verifyMulti(!$revokedReadable, 'Token revogado foi revelado.');
    [$status] = multiHttp('api.php/customer', $guest, null, $auth, $client);
    verifyMulti($status === 401, 'Token revogado ainda funciona.');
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
