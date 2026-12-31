<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once dirname(__DIR__) . '/app/admin.php';

$root = dirname(__DIR__);
$tag = 'http-test-' . bin2hex(random_bytes(8));
$path = $root . '/storage/' . $tag . '.sqlite';
$log = $root . '/storage/' . $tag . '.log';
$sessions = $root . '/storage/' . $tag . '-sessions';
$platformDir = $root . '/storage/' . $tag . '-platform';
$legacyRequests = false;
$port = 18766;
$process = null;
$cookie = '';
$checks = 0;

function checkHttp(bool $condition, string $description): void
{
    global $checks;
    if (!$condition) {
        throw new RuntimeException($description);
    }
    $checks++;
}

function requestTest(string $path, ?array $post = null, array $headers = [], ?string $json = null): array
{
    global $port,$cookie,$legacyRequests;
    if ($legacyRequests) $path .= (str_contains($path, '?') ? '&' : '?') . 'tenant=principal';
    $headers[] = 'Connection: close';
    if ($cookie !== '') $headers[] = 'Cookie: ' . $cookie;
    if ($post !== null) $headers[] = 'Content-Type: application/x-www-form-urlencoded';
    if ($json !== null) $headers[] = 'Content-Type: application/json';
    $opts = ['http' => ['method' => $post !== null || $json !== null ? 'POST' : 'GET',
        'header' => implode("\r\n", $headers), 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 8]];
    if ($post !== null || $json !== null) $opts['http']['content'] = $json ?? http_build_query($post);
    $body = @file_get_contents('http://127.0.0.1:' . $port . '/' . ltrim($path, '/'), false, stream_context_create($opts));
    if ($body === false) throw new RuntimeException('Servidor HTTP indisponível.');
    $response = $http_response_header ?? [];
    foreach ($response as $line) {
        if (preg_match('/^Set-Cookie:\s*([^;]+)/i', $line, $m)) $cookie = $m[1];
    }
    preg_match('/\s(\d{3})\s/', $response[0] ?? '', $m);
    return [(int) ($m[1] ?? 0),$body,$response];
}

function csrfFrom(string $html): string
{
    if (!preg_match('/name="csrf" value="([a-f0-9]{64})"/', $html, $m)) {
        throw new RuntimeException('CSRF não encontrado.');
    }
    return $m[1];
}

try {
    putenv('CASHPLUS_DB_PATH=' . $path);
    putenv('CASHPLUS_SESSION_PATH=' . $sessions);
    mkdir($platformDir, 0700);
    putenv('CASHPLUS_PLATFORM_DB_PATH=' . $platformDir . '/platform.sqlite');
    $initial = connectDatabase($path);
    $initial = null;
    $process = proc_open([PHP_BINARY,'-S','127.0.0.1:' . $port,'-t',$root,$root . '/router.php'],
        [0 => ['pipe','r'], 1 => ['file',$log,'a'], 2 => ['file',$log,'a']], $pipes, $root, null, ['bypass_shell' => true]);
    if (!is_resource($process)) throw new RuntimeException('Não foi possível iniciar o servidor.');
    fclose($pipes[0]);
    $ready = false;
    for ($i = 0; $i < 50; $i++) {
        $socket = @stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $errstr, 0.2);
        if ($socket) { fclose($socket); $ready = true; break; }
        usleep(100000);
    }
    checkHttp($ready, 'Servidor HTTP não iniciou.');
    [$status,$html] = requestTest('/');
    checkHttp($status === 200 && str_contains($html, 'Transforme cada estadia') && str_contains($html, '?page=login') &&
        str_contains($html, 'class="m-logo"') && str_contains($html, 'multicash-logo-reverse.svg') &&
        str_contains($html, 'Solicitar demonstração'), 'Apresentação comercial ausente.');
    $csrf = csrfFrom($html);
    [$status] = requestTest('/assets/marketing.css');
    checkHttp($status === 200, 'Estilos comerciais indisponíveis.');
    [$status] = requestTest('/assets/multicash.svg');
    checkHttp($status === 200, 'Ícone comercial indisponível.');
    [$status,$logo] = requestTest('/assets/multicash-logo.svg');
    checkHttp($status === 200 && str_contains($logo, 'Multicash') && str_contains($logo, '#087D72'),
        'Logotipo horizontal indisponível.');
    [$status,$logoReverse] = requestTest('/assets/multicash-logo-reverse.svg');
    checkHttp($status === 200 && str_contains($logoReverse, '#fff') && str_contains($logoReverse, 'Multicash'),
        'Logotipo horizontal para cabeçalho escuro indisponível.');
    [$status,$symbolReverse] = requestTest('/assets/multicash-symbol-reverse.svg');
    checkHttp($status === 200 && str_contains($symbolReverse, '<path') && !str_contains($symbolReverse, '<rect width="64"'),
        'Símbolo isolado para painel indisponível.');
    [$status,$smallLogo] = requestTest('/assets/multicash-small.webp');
    checkHttp($status === 200 && substr($smallLogo, 0, 4) === 'RIFF' && substr($smallLogo, 8, 4) === 'WEBP' &&
        hash('sha256', $smallLogo) === '6960cecc24fa07c68daef8bf9c588fa972878cf1792bbb4e44c0601ce8a5f8e0',
        'Arquivo original da logo pequena indisponível.');
    [$status] = requestTest('?page=dashboard');
    checkHttp($status === 303, 'Painel público não redirecionou para login.');
    [$status] = requestTest('/', ['action' => 'demo_request','csrf' => 'inválido']);
    checkHttp($status === 403, 'Solicitação comercial sem CSRF foi aceita.');
    [$status] = requestTest('?page=home', ['action' => 'demo_request','csrf' => $csrf, 'name' => 'Contato',
        'hotel' => 'Hotel','email' => 'contato@example.com']);
    checkHttp($status === 303, 'Validação de consentimento não redirecionou.');
    require_once $root . '/app/tenancy.php';
    $commercialDb = platformDatabase();
    checkHttp(queryOne($commercialDb, 'SELECT id FROM commercial_requests') === null, 'Contato sem consentimento foi gravado.');
    [$status] = requestTest('?page=home', ['action' => 'demo_request','csrf' => $csrf, 'name' => 'Contato Teste',
        'hotel' => 'Hotel Teste','email' => 'contato@example.com','phone' => '(35) 99999-1234','consent' => '1']);
    checkHttp($status === 303, 'Solicitação comercial falhou.');
    [$status,$html] = requestTest('?page=platform_login');
    checkHttp($status === 200 && str_contains($html, 'Entrar na plataforma') &&
        !str_contains($html, 'Configuração inicial da plataforma') && !str_contains($html, '?page=platform_setup'),
        'Configuração inicial foi exposta no login da plataforma.');
    createPlatformUser($commercialDb, ['name'=>'Plataforma','email'=>'platform@example.com','password'=>'senha-plataforma-123']);
    [$status,$html] = requestTest('?page=platform_login');
    [$status] = requestTest('?page=platform_login', ['action'=>'platform_login','csrf'=>csrfFrom($html),
        'email'=>'platform@example.com','password'=>'senha-plataforma-123']);
    checkHttp($status === 303, 'Login da plataforma falhou.');
    [$status,$html] = requestTest('?page=platform');
    checkHttp($status === 200 && str_contains($html, 'Contato Teste') && str_contains($html, 'Hotel Teste'), 'Lista comercial indisponível.');
    $requestId = (int) queryOne($commercialDb, 'SELECT id FROM commercial_requests')['id'];
    [$status] = requestTest('?page=platform', ['action' => 'platform_contacted','csrf' => csrfFrom($html),'id' => $requestId]);
    checkHttp($status === 303 && queryOne($commercialDb, 'SELECT status FROM commercial_requests WHERE id=?', [$requestId])['status'] === 'contacted',
        'Status comercial não atualizado.');
    [$status,$html] = requestTest('?page=platform');
    [$status] = requestTest('?page=platform', ['action' => 'platform_delete','csrf' => csrfFrom($html),'id' => $requestId]);
    checkHttp($status === 303 && queryOne($commercialDb, 'SELECT id FROM commercial_requests WHERE id=?', [$requestId]) === null,
        'Exclusão comercial falhou.');
    [$status,$html] = requestTest('?page=platform');
    [$status] = requestTest('?page=platform', ['action'=>'platform_logout','csrf'=>csrfFrom($html)]);
    $legacyRequests = true;
    [$status,$html] = requestTest('?page=login');
    checkHttp($status === 200 && str_contains($html, 'Configure o administrador'), 'Tela de acesso inicial ausente.');
    $csrf = csrfFrom($html);
    [$status] = requestTest('/', ['action' => 'setup','csrf' => 'inválido']);
    checkHttp($status === 403, 'CSRF não bloqueou a ação.');
    [$status] = requestTest('/', ['action' => 'setup','csrf' => $csrf,'name' => 'Admin Teste',
        'email' => 'admin@example.com','password' => 'senha-segura-teste-123','confirm' => 'senha-segura-teste-123']);
    checkHttp($status === 303, 'Configuração inicial falhou: HTTP ' . $status);
    [$status,$html] = requestTest('?page=dashboard');
    checkHttp($status === 200 && str_contains($html, 'Dashboard'), 'Dashboard indisponível.');
    $csrf = csrfFrom($html);
    foreach (['customers','customer','checkout','redeem','transactions','stays','reservations','reservation','reviews','review','program','rules','rule',
        'categories','notifications','channels','outbox','surveys','draws','draw','campaigns','campaign',
        'rewards','reward','reward_redeem','vouchers','reports','integrations','users','account','audit','survey_settings','credit','whatsapp_connect'] as $page) {
        [$status,$html] = requestTest('?page=' . $page);
        checkHttp($status === 200 && str_contains($html, '</html>') && !str_contains($html, 'Não foi possível abrir o Multicash'),
            'Falha na página ' . $page);
    }
    [$status,$html] = requestTest('?page=notice&event=credit&channel=email');
    checkHttp($status === 200 && str_contains($html, 'name="body"'), 'Editor de e-mail indisponível.');
    [$status] = requestTest('/', ['action' => 'notice','csrf' => $csrf,'_return' => 'notice',
        'event' => 'credit','channel' => 'email','subject' => 'Crédito','body' => 'Olá, {nome}.']);
    checkHttp($status === 303, 'Edição de e-mail falhou.');
    $db = connectDatabase($path);
    checkHttp(queryOne($db, "SELECT body FROM notification_templates WHERE event='credit' AND channel='email'")['body'] === 'Olá, {nome}.',
        'Mensagem de e-mail não foi gravada.');
    [$status] = requestTest('/', ['action' => 'notice','csrf' => $csrf,'_return' => 'notice',
        'event' => 'credit','channel' => 'whatsapp','body' => 'Olá, {nome}.','template_name' => 'credito_v1',
        'language' => 'pt_BR','enabled' => '1']);
    checkHttp($status === 303 && (int) queryOne($db,
        "SELECT enabled FROM notification_templates WHERE event='credit' AND channel='whatsapp'")['enabled'] === 0,
        'WhatsApp foi ativado sem aprovação.');
    [$status] = requestTest('/', ['action' => 'customer','csrf' => $csrf,'_return' => 'customer',
        'name' => 'Cliente Teste','cpf'=>'52998224725','sex'=>'feminino','email' => 'cliente@example.com','phone' => '35999991234']);
    checkHttp($status === 303, 'Cadastro falhou.');
    $db = connectDatabase($path);
    $customer = queryOne($db, "SELECT * FROM customers WHERE name='Cliente Teste'");
    checkHttp($customer !== null, 'Cliente não foi persistido.');
    [$status] = requestTest('/', ['action' => 'checkout','csrf' => $csrf,'_return' => 'checkout',
        'customer_id' => $customer['id'],'stay_id' => 'HTTP-1','stay_type' => 'Hotel','total' => '1000.00','checkout_date' => date('Y-m-d')]);
    checkHttp($status === 303 && (new Loyalty($db))->balance((int) $customer['id']) === 0, 'Checkout manual não foi bloqueado.');
    (new Loyalty($db))->checkout((int) $customer['id'], 'HTTP-1', 100000, 'Hotel', date('Y-m-d'));
    [$status,$html] = requestTest('?portal=' . $customer['portal_token']);
    checkHttp($status === 200 && str_contains($html, 'R$ 50,00'), 'Portal indisponível.');
    $portalCsrf = csrfFrom($html);
    $stay = queryOne($db, "SELECT id FROM stays WHERE external_id='HTTP-1'");
    [$status] = requestTest('/', ['action' => 'survey','csrf' => $portalCsrf,'portal_token' => $customer['portal_token'],
        'stay_id' => $stay['id'],'score' => '10']);
    checkHttp($status === 303 && queryOne($db, 'SELECT id FROM surveys') !== null, 'Pesquisa falhou.');
    $key = rotateApiKey($db, 1, false);
    [$status] = requestTest('?api=customer', null, ['Authorization: Bearer errado'], '{}');
    checkHttp($status === 401, 'Sincronização não bloqueou chave inválida.');
    $pmsCustomer = ['external_id'=>'desbravador:1:987','name'=>'Cliente PMS','email'=>'pms@example.com'];
    [$status,$body] = requestTest('?api=customer', null, ['Authorization: Bearer ' . $key], json_encode($pmsCustomer));
    checkHttp($status === 200 && !empty(json_decode($body, true)['customer_id']), 'Cadastro PMS falhou.');
    $pmsId = json_decode($body, true)['customer_id'];
    $pmsCustomer['name'] = 'Cliente PMS atualizado';
    [$status,$body] = requestTest('?api=customer', null, ['Authorization: Bearer ' . $key], json_encode($pmsCustomer));
    checkHttp($status === 200 && json_decode($body, true)['customer_id'] === $pmsId &&
        queryOne($db, 'SELECT name FROM customers WHERE id=?', [$pmsId])['name'] === $pmsCustomer['name'], 'Atualização PMS falhou.');
    [$status,$body] = requestTest('?api=reservation', null, ['Authorization: Bearer ' . $key], json_encode([
        'external_id' => 'PMS-RES-1','customer_id' => (int) $customer['id'],
        'arrival_date' => date('Y-m-d'),'status' => 'confirmed']));
    checkHttp($status === 200 && json_decode($body, true)['revision'] === 1, 'Sincronização de reserva falhou.');
    [$status] = requestTest('?api=review', null, ['Authorization: Bearer ' . $key], json_encode([
        'source' => 'Google','external_id' => 'review-1','review_date' => date('Y-m-d'),'rating' => 5,'body' => 'Quarto limpo']));
    checkHttp($status === 200 && queryOne($db, 'SELECT id FROM external_reviews') !== null, 'Avaliação API falhou.');
    [$status,$html] = requestTest('?page=reviews');
    checkHttp($status === 200 && str_contains($html, 'Quarto limpo') && str_contains($html, 'Limpeza'), 'Análise não exibida.');
    [$status,$body] = requestTest('?page=customer_lookup&q=Cliente%20Teste');
    checkHttp($status === 200 && json_decode($body, true)[0]['name'] === 'Cliente Teste', 'Busca de cliente falhou.');
    [$status] = requestTest('/', ['action'=>'survey_settings_save','csrf'=>$csrf,'_return'=>'survey_settings',
        'survey_intro'=>'Sua experiência','survey_question'=>'Você recomenda?','survey_comment_label'=>'Comentário',
        'survey_delay_hours'=>'12']);
    checkHttp($status === 303 && queryOne($db, 'SELECT survey_question FROM settings WHERE id=1')['survey_question'] === 'Você recomenda?',
        'Edição da pesquisa falhou.');
    [$status,$html] = requestTest('?portal=' . $customer['portal_token']);
    checkHttp($status === 200 && str_contains($html, 'Sua experiência'), 'Pesquisa editada ausente no portal.');
    [$status] = requestTest('?api=balance', null, ['Authorization: Bearer errado'], '{}');
    checkHttp($status === 401, 'API não bloqueou chave inválida.');
    [$status,$body] = requestTest('?api=balance', null, ['Authorization: Bearer ' . $key],
        json_encode(['customer_id' => (int) $customer['id']]));
    checkHttp($status === 200 && json_decode($body, true)['balance_cents'] === 5000, 'Consulta API falhou.');
    executeSql($db, 'INSERT INTO reservations(external_id,customer_id,arrival_date,status,updated_at) VALUES (?,?,?,?,?)',
        ['res-api-1',$customer['id'],date('Y-m-d', time()-86400),'checked_out',utcNow()]);
    $checkout = ['status' => 'checked_out','reservation_external_id'=>'res-api-1','customer_id' => (int) $customer['id'],'stay_id' => 'API-1',
        'total_cents' => 20000,'stay_type' => 'Hotel','checkout_date' => date('Y-m-d')];
    [$status,$body] = requestTest('?api=checkout', null, ['Authorization: Bearer ' . $key], json_encode($checkout));
    checkHttp($status === 200 && json_decode($body, true)['cashback_cents'] === 1000, 'Checkout API falhou.');
    [$status] = requestTest('?api=checkout', null, ['Authorization: Bearer ' . $key], json_encode($checkout));
    checkHttp($status === 200 && (new Loyalty($db))->balance((int) $customer['id']) === 6000, 'API duplicou crédito.');
    [$status] = requestTest('?api=redeem', null, ['Authorization: Bearer ' . $key], json_encode([
        'customer_id' => (int) $customer['id'],'cashback_cents' => 1000,'purchase_cents' => 10000,
        'reference' => 'Compra API','request_id' => 'api-test-1']));
    checkHttp($status === 200 && (new Loyalty($db))->balance((int) $customer['id']) === 5000, 'Resgate API falhou.');
    [$status] = requestTest('/', ['action'=>'manual_credit','csrf'=>$csrf,'_return'=>'credit',
        'customer_lookup'=>'52998224725','cashback'=>'20.00','reason'=>'Ajuste de teste','request_key'=>'manual-http']);
    checkHttp($status === 303 && (new Loyalty($db))->balance((int) $customer['id']) === 7000, 'Crédito manual falhou.');
    [$status] = requestTest('/', ['action'=>'redeem','csrf'=>$csrf,'_return'=>'redeem',
        'customer_lookup'=>'52998224725','cashback'=>'10.00','request_key'=>'redeem-http']);
    checkHttp($status === 303 && (new Loyalty($db))->balance((int) $customer['id']) === 6000, 'Resgate de balcão falhou.');
    [$status,$html] = requestTest('/');
    checkHttp($status === 200 && str_contains($html, 'Abrir painel'), 'Apresentação autenticada não oferece acesso ao painel.');
    [$status] = requestTest('?page=login');
    checkHttp($status === 303, 'Sessão autenticada não redirecionou ao painel.');
    $csrf = csrfFrom($html);
    [$status] = requestTest('/', ['action' => 'logout','csrf' => $csrf]);
    checkHttp($status === 303, 'Saída falhou.');
    $legacyRequests = false;
    [$status,$html] = requestTest('?page=login');
    checkHttp($status === 200 && str_contains($html, 'Entrar no painel') && !str_contains($html, 'Configure o administrador'),
        'Tela de login indisponível após saída.');
    $csrf = csrfFrom($html);
    [$status] = requestTest('?page=login', ['action' => 'tenant_login','csrf' => $csrf,'email' => 'admin@example.com',
        'password' => 'senha-segura-teste-123']);
    checkHttp($status === 303, 'Login pela página pública falhou.');
    echo "HTTP: $checks verificações aprovadas.\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'HTTP falhou: ' . $e->getMessage() . PHP_EOL);
    if (is_file($log)) {
        $lines = file($log, FILE_IGNORE_NEW_LINES);
        foreach ($lines as $line) {
            if (str_contains($line, 'Multicash')) fwrite(STDERR, $line . PHP_EOL);
        }
    }
    $checks = -1;
} finally {
    if (is_resource($process)) {
        proc_terminate($process);
        proc_close($process);
    }
    unset($db, $commercialDb, $initial);
    foreach ([$path,$path . '-wal',$path . '-shm',$log] as $file) {
        if (is_file($file)) @unlink($file);
    }
    if (is_dir($sessions)) {
        foreach (glob($sessions . '/sess_*') ?: [] as $file) @unlink($file);
        @rmdir($sessions);
    }
    if (is_dir($platformDir)) {
        foreach (['platform.sqlite','platform.sqlite-wal','platform.sqlite-shm'] as $file) if (is_file($platformDir . '/' . $file)) @unlink($platformDir . '/' . $file);
        @rmdir($platformDir);
    }
}
exit($checks < 0 ? 1 : 0);
