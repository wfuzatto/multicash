<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__) . '/app/tenancy.php';
require_once dirname(__DIR__) . '/app/customer_registration.php';
require_once dirname(__DIR__) . '/app/integration_tokens.php';
require_once dirname(__DIR__) . '/app/integration_operations.php';
require_once dirname(__DIR__) . '/app/worker.php';
require_once dirname(__DIR__) . '/app/reports.php';

if (getenv('CASHPLUS_TEST_MYSQL') !== '1' ||
    !preg_match('/^cashplus_test_[a-z0-9_]+$/D', (string) (mysqlConfig()['database'] ?? '')) ||
    !in_array(strtolower((string) (mysqlConfig()['host'] ?? '')), ['127.0.0.1','localhost'], true)) {
    fwrite(STDERR, "Use uma base local vazia com nome cashplus_test_ e habilite CASHPLUS_TEST_MYSQL.\n");
    exit(1);
}
putenv('CASHPLUS_DB_DRIVER=mysql');
$testDir = dirname(__DIR__) . '/storage/mysql-case-' . bin2hex(random_bytes(8));
if (!mkdir($testDir, 0700)) throw new RuntimeException('Diretório de teste indisponível.');
putenv('CASHPLUS_PLATFORM_DB_PATH=' . $testDir . '/platform.sqlite');
putenv('CASHPLUS_DB_PATH=' . $testDir . '/legacy.sqlite');
$raw = mysqlOpen('platform');
if ($raw->nativeQuery('SHOW TABLES')->fetchColumn() !== false) {
    fwrite(STDERR, "A base de teste precisa estar vazia.\n"); exit(1);
}
$checks = 0;
$ok = static function (bool $condition, string $message) use (&$checks): void {
    if (!$condition) throw new RuntimeException($message);
    $checks++;
};
$exit = 0;
$server = null;
try {
    $platform = platformDatabase();
    $admin = createPlatformUser($platform, ['name'=>'Master','email'=>'master@example.com','password'=>'senha-master-teste']);
    // Simulate the previous platform schema in this isolated, initially empty test database.
    $platform->nativeExec('DROP TABLE ' . mysqlIdentifier($platform->prefix() . 'platform_integration_tokens'));
    $platform->nativeExec("UPDATE cp_schema_versions SET version=1 WHERE scope='platform'");
    mysqlInstallSchema($platform);
    $ok(mysqlSchemaReady($platform) && queryOne($platform, 'SELECT id FROM platform_users WHERE id=?', [$admin]),
        'Atualização do esquema da plataforma perdeu dados.');
    $data = ['hotel'=>'Hotel A','name'=>'Administrador','email'=>'a@example.com','password'=>'senha-hotel-teste',
        'confirm'=>'senha-hotel-teste','plan'=>'completo'];
    $a = provisionTenant($platform, $data);
    $b = provisionTenant($platform, array_merge($data, ['hotel'=>'Hotel B','email'=>'b@example.com']));
    changeSubscription($platform, $a['id'], 'approve', $admin);
    changeSubscription($platform, $b['id'], 'approve', $admin);
    $search = searchPublicCustomerHotels($platform, 'hotel b');
    $ok(count($search['hotels']) === 1 && $search['hotels'][0]['slug'] === $b['slug'], 'Busca parcial MySQL falhou.');
    $ok(!searchPublicCustomerHotels($platform, 'Hotel%')['hotels'], 'Busca MySQL aceitou curinga.');
    $da = activateTenant($a, $platform);
    $service = new Loyalty($da, 1);
    $customer = $service->saveCustomer(['name'=>'Cliente A','email'=>'cliente@example.com']);
    $dbB = activateTenant($b, $platform);
    $ok($da->prefix() === $dbB->prefix() && !queryOne($dbB, 'SELECT id FROM customers WHERE id=?', [$customer]),
        'Estrutura compartilhada ou isolamento incorreto.');
    executeSql($dbB, 'UPDATE customers SET name=? WHERE id=? OR id=?', ['Alterado', $customer, $customer]);
    $ok(queryOne($da, 'SELECT name FROM customers WHERE id=?', [$customer])['name'] === 'Cliente A',
        'Atualização atravessou hotéis.');
    $ok(resolveCustomerLookup($da, 'Cliente A') === $customer && customerLookupRows($da, 'Cliente')[0]['id'] === $customer,
        'Busca de cliente MySQL falhou.');
    $manual = $service->manualCredit($customer, 1000, 'Ajuste', 'mysql:manual');
    $ok($manual === $service->manualCredit($customer, 1000, 'Ajuste', 'mysql:manual'), 'Crédito manual duplicado.');
    $service->reverse($manual);
    $stay = $service->checkout($customer, 'RES-1', 100000, 'Hospedagem', date('Y-m-d'));
    $ok((int) $stay['credit_cents'] === 5000 && $service->balance($customer) === 5000, 'Crédito incorreto.');
    $ok((int) $service->checkout($customer, 'RES-1', 100000, 'hospedagem', date('Y-m-d'))['id'] === (int) $stay['id'], 'Checkout duplicado.');
    $service->redeem($customer, 1000, 100000, 'Teste', 'mysql:test');
    $ok($service->balance($customer) === 4000, 'Resgate incorreto.');
    saveReview($da, ['source'=>'Google','external_id'=>'rev-1','review_date'=>date('Y-m-d'),'rating'=>'4','body'=>'Quarto limpo']);
    saveReview($da, ['source'=>'Google','external_id'=>'rev-1','review_date'=>date('Y-m-d'),'rating'=>'5','body'=>'Muito bom']);
    $ok((int) queryOne($da, 'SELECT COUNT(*) AS n FROM external_reviews')['n'] === 1, 'Revisão duplicada.');
    $ok(hotelMetrics($da, date('Y-m-d'))['generated'] === 5000, 'Métricas incorretas.');
    $ok(count(reviewInsights($da, date('Y-m-d'))['recent']) === 1, 'Análise incorreta.');
    $db = activateTenant($b, $platform);
    $oldToken = createIntegrationToken($platform, $b['id'], 'Token legado', ['customer:write'], $admin);
    $platform->nativeExec('ALTER TABLE ' . mysqlIdentifier($platform->prefix() . 'platform_integration_tokens') . ' DROP COLUMN token_ciphertext');
    $platform->nativeExec("UPDATE cp_schema_versions SET version=2 WHERE scope='platform'");
    mysqlInstallSchema($platform);
    $oldRecord = integrationTokenFromRequest($platform, ['HTTP_AUTHORIZATION'=>'Bearer ' . $oldToken]);
    $ok(mysqlSchemaReady($platform) && $oldRecord && $oldRecord['token_ciphertext'] === null, 'Migração do token legado falhou.');
    try { revealIntegrationToken($platform, $b['id'], $oldRecord['id']); $oldReadable = true; }
    catch (ValidationException $e) { $oldReadable = false; }
    $ok(!$oldReadable, 'Token legado não deveria ser recuperável.');
    $integrationToken = createIntegrationToken($platform, $b['id'], 'Teste', ['customer:write','integration:validate'], $admin);
    $integrationRecord = integrationTokenFromRequest($platform, ['HTTP_AUTHORIZATION'=>'Bearer ' . $integrationToken]);
    $ok($integrationRecord && integrationAllows($integrationRecord, 'customer:write') && !integrationAllows($integrationRecord, 'redeem:write'), 'Escopos MySQL incorretos.');
    $ok(revealIntegrationToken($platform, $b['id'], $integrationRecord['id']) === $integrationToken &&
        !str_contains($integrationRecord['token_ciphertext'], $integrationToken), 'Recuperação segura do token MySQL falhou.');
    $validation = integrationExecute($db, 'validate', ['action'=>'customer','payload'=>['external_id'=>'teste:1','name'=>'Teste']], $integrationRecord);
    $ok($validation['valid'] && !queryOne($db, 'SELECT id FROM customers WHERE external_id=?', ['teste:1']), 'Validação MySQL alterou dados.');
    revokeIntegrationToken($platform, $b['id'], $integrationRecord['id']);
    $ok(!integrationTokenFromRequest($platform, ['HTTP_AUTHORIZATION'=>'Bearer ' . $integrationToken]), 'Revogação MySQL falhou.');
    $ok((int) queryOne($db, 'SELECT COUNT(*) AS n FROM customers')['n'] === 0, 'Dados cruzados.');
    registerPublicCustomer($da, ['name'=>'Cliente Público','cpf'=>'52998224725','sex'=>'feminino','email'=>'publico@example.com','consent'=>'1']);
    registerPublicCustomer($da, ['name'=>'Alterado','cpf'=>'52998224725','sex'=>'feminino','email'=>'PUBLICO@example.com','consent'=>'1','email_opt_in'=>'1']);
    $publicCustomer = queryOne($da, 'SELECT * FROM customers WHERE email=?', ['publico@example.com']);
    $ok($publicCustomer && $publicCustomer['name'] === 'Cliente Público' && (int) $publicCustomer['email_opt_in'] === 0 &&
        (int) queryOne($da, 'SELECT COUNT(*) AS n FROM customers WHERE LOWER(email)=?', ['publico@example.com'])['n'] === 1,
        'Cadastro público duplicado ou alterado.');
    $ok(!queryOne($db, 'SELECT id FROM customers WHERE email=?', ['publico@example.com']), 'Cadastro público cruzou hotéis.');
    $ok(count(matchingTenantAccounts($platform, 'a@example.com', 'senha-hotel-teste', '127.0.0.1')) === 1, 'Login falhou.');
    $ok(password_verify('senha-master-teste', queryOne($platform, 'SELECT password_hash FROM platform_users WHERE id=?', [$admin])['password_hash']), 'Master inválido.');
    changeSubscription($platform, $b['id'], 'suspend', $admin);
    $ok(!tenantOperational($platform, $b), 'Suspensão falhou.');
    mkdir($testDir . '/sessions', 0700);
    putenv('CASHPLUS_SESSION_PATH=' . $testDir . '/sessions');
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if (!$socket) throw new RuntimeException('Porta de teste indisponível.');
    $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
    fclose($socket);
    $root = dirname(__DIR__);
    $server = proc_open([PHP_BINARY,'-S','127.0.0.1:' . $port,'-t',$root,$root . '/router.php'],
        [0=>['pipe','r'],1=>['file',$testDir . '/server.log','a'],2=>['file',$testDir . '/server.log','a']],
        $pipes, $root, null, ['bypass_shell'=>true]);
    if (!is_resource($server)) throw new RuntimeException('Servidor HTTP de teste indisponível.');
    fclose($pipes[0]);
    for ($i=0; $i<50; $i++) {
        $socket = @stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $errstr, 0.2);
        if ($socket) { fclose($socket); break; }
        usleep(100000);
    }
    $request = static function (string $path, string &$cookie, ?array $post = null) use ($port): array {
        $headers = ['Connection: close'];
        if ($cookie !== '') $headers[] = 'Cookie: ' . $cookie;
        if ($post !== null) $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        $options = ['method'=>$post === null ? 'GET' : 'POST', 'header'=>implode("\r\n", $headers),
            'ignore_errors'=>true,'follow_location'=>0,'timeout'=>10];
        if ($post !== null) $options['content'] = http_build_query($post);
        $body = file_get_contents('http://127.0.0.1:' . $port . '/' . $path, false, stream_context_create(['http'=>$options]));
        $response = $http_response_header ?? [];
        foreach ($response as $line) if (preg_match('/^Set-Cookie:\s*([^;]+)/i', $line, $m)) $cookie = $m[1];
        preg_match('/\s(\d{3})\s/', $response[0] ?? '', $m);
        return [(int) ($m[1] ?? 0), $body, implode("\n", $response)];
    };
    $cookie = '';
    [$status,$html] = $request('?page=platform_login', $cookie);
    if (!preg_match('/name="csrf" value="([a-f0-9]{64})"/', $html, $m)) throw new RuntimeException('CSRF ausente.');
    [$status] = $request('?page=platform_login', $cookie, ['action'=>'platform_login','csrf'=>$m[1],
        'email'=>'master@example.com','password'=>'senha-master-teste']);
    $ok($status === 303, 'Login HTTP master falhou.');
    [$status,$html] = $request('?page=platform', $cookie);
    $ok($status === 200 && str_contains($html, 'Hotel A'), 'Painel HTTP master falhou.');
    $cookie = '';
    [$status,$html] = $request('?page=login', $cookie);
    if (!preg_match('/name="csrf" value="([a-f0-9]{64})"/', $html, $m)) throw new RuntimeException('CSRF ausente.');
    [$status] = $request('?page=login', $cookie, ['action'=>'tenant_login','csrf'=>$m[1],
        'email'=>'a@example.com','password'=>'senha-hotel-teste']);
    $ok($status === 303, 'Login HTTP de empresa falhou.');
    [$status,$html] = $request('?page=dashboard', $cookie);
    $ok($status === 200 && str_contains($html, 'Movimentações recentes') &&
        str_contains($html, 'Faturamento por mês'), 'Dashboard HTTP MySQL falhou.');
    [$status,$html] = $request('?tenant=' . $a['slug'] . '&page=customers', $cookie);
    $ok($status === 200 && str_contains($html, 'Cliente A'), 'Consulta HTTP de clientes falhou.');
    $ok(preg_match('~page=customer&amp;id=([0-9a-f-]{36})~', $html, $uuid) === 1, 'Link UUID MySQL ausente.');
    [$status,$detail] = $request('?tenant=' . $a['slug'] . '&page=customer&id=' . $uuid[1], $cookie);
    $ok($status === 200 && str_contains($detail, 'Ficha do cliente'), 'Ficha UUID MySQL falhou.');
    [$status] = $request('?tenant=' . $a['slug'] . '&page=customer&id=1', $cookie);
    $ok($status === 404, 'ID numérico MySQL foi aceito.');
    changeSubscription($platform, $b['id'], 'reactivate', $admin);
    // MCP over HTTP must use the same shared tables and the token's tenant, even for identical external IDs.
    $mcp = static function (?string $token, array $message, array $extra = []) use ($port): array {
        $headers = ['Content-Type: application/json','Accept: application/json, text/event-stream','Connection: close', ...$extra];
        if ($token !== null) $headers[] = 'Authorization: Bearer ' . $token;
        $context = stream_context_create(['http'=>['method'=>'POST','header'=>implode("\r\n", $headers),
            'content'=>json_encode($message, JSON_THROW_ON_ERROR),'ignore_errors'=>true,'follow_location'=>0,'timeout'=>10]]);
        $body = file_get_contents('http://127.0.0.1:' . $port . '/mcp.php', false, $context);
        preg_match('/\s(\d{3})\s/', $http_response_header[0] ?? '', $match);
        return [(int) ($match[1] ?? 0), $body === false ? null : json_decode($body, true)];
    };
    $rpc = static fn(string $method, array $params = []) => ['jsonrpc'=>'2.0','id'=>1,'method'=>$method,'params'=>$params];
    $call = static fn(string $name, array $arguments) => $rpc('tools/call', ['name'=>'cashplus_' . $name,'arguments'=>$arguments]);
    $scopes = array_keys(integrationScopes());
    $tokenA = createIntegrationToken($platform, $a['id'], 'MCP A', $scopes, $admin);
    $tokenB = createIntegrationToken($platform, $b['id'], 'MCP B', $scopes, $admin);
    [$status] = $mcp(null, $rpc('tools/list'));
    $ok($status === 401, 'MCP aceitou acesso sem token.');
    [$status,$reply] = $mcp($tokenA, $rpc('initialize', ['protocolVersion'=>'2025-11-25','capabilities'=>new stdClass(),
        'clientInfo'=>['name'=>'mysql-qa','version'=>'1']]));
    $ok($status === 200 && ($reply['result']['protocolVersion'] ?? '') === '2025-11-25', 'Inicialização MCP MySQL falhou.');
    [$status,$reply] = $mcp($oldToken, $rpc('tools/list'));
    $ok($status === 200 && array_column($reply['result']['tools'] ?? [], 'name') === ['multicash_customer'],
        'Token legado ou escopos MCP falharam após migração.');
    [$status] = $mcp($tokenA, $rpc('tools/list'), ['Origin: https://evil.example']);
    $ok($status === 403, 'MCP aceitou origem inválida.');
    [$status] = $mcp($tokenA, ['jsonrpc'=>'2.0','method'=>'notifications/initialized']);
    $ok($status === 202, 'Notificação MCP falhou.');
    $person = ['external_id'=>'mcp:mesmo','name'=>'Pessoa MCP'];
    [$status,$reply] = $mcp($tokenA, $call('customer', $person));
    $mcpA = $reply['result']['structuredContent']['customer_id'] ?? 0;
    $ok($status === 200 && $mcpA > 0, 'Cadastro MCP A falhou.');
    [$status,$reply] = $mcp($tokenB, $call('customer', $person));
    $mcpB = $reply['result']['structuredContent']['customer_id'] ?? 0;
    $ok($status === 200 && $mcpB > 0 && $mcpB !== $mcpA, 'Cadastro MCP cruzou hotéis.');
    [$status,$reply] = $mcp($tokenA, $call('customer', $person + ['tenant_id'=>$b['id']]));
    $ok($status === 200 && !empty($reply['result']['isError']), 'MCP aceitou campo de hotel não documentado.');
    [$status,$reply] = $mcp($tokenB, $call('balance', ['customer_id'=>$mcpA]));
    $ok($status === 200 && !empty($reply['result']['isError']), 'MCP leu saldo de outro hotel.');
    require_once dirname(__DIR__) . '/app/desk_settings.php';
    saveSurveySettings($da, ['survey_intro'=>'Experiência','survey_question'=>'Recomenda?',
        'survey_comment_label'=>'Comentário','survey_delay_hours'=>'24','survey_questions'=>[
            ['text'=>'Atendimento','type'=>'single','options'=>"Bom\nRegular"]]],
        (int) queryOne($da, 'SELECT id FROM users LIMIT 1')['id']);
    $questions = surveyQuestions(queryOne($da, 'SELECT survey_questions FROM settings WHERE id=1')['survey_questions']);
    $ok(count($questions) === 1 && empty(queryOne($dbB, 'SELECT survey_questions FROM settings WHERE id=1')['survey_questions']),
        'Perguntas cruzaram hotéis.');
    $extraStay = $service->checkout($customer, 'RES-PESQUISA', 100000, 'Hospedagem', date('Y-m-d'));
    $service->survey($customer, (int) $extraStay['id'], 10, '', ['Bom'], surveyQuestionVersion($questions));
    $ok(surveyQuestions(queryOne($da, 'SELECT answers_json FROM surveys WHERE stay_id=?', [$extraStay['id']])['answers_json'])[0]['answer'] === 'Bom',
        'Resposta personalizada não foi salva.');
    executeSql($da, 'UPDATE settings SET survey_questions=NULL WHERE id=1');
    executeSql($da, 'UPDATE settings SET points_per_real=2 WHERE id=1');
    foreach ([[$da,$mcpA],[$dbB,$mcpB]] as [$tenantDb,$holder]) {
        saveReservation($tenantDb, ['external_id'=>'mcp:res','customer_id'=>$holder,'arrival_date'=>date('Y-m-d', time()-86400),'status'=>'checked_out']);
    }
    $checkout = ['status'=>'checked_out','stay_id'=>'mcp:stay','reservation_external_id'=>'mcp:res','customer_id'=>$mcpA,'total_cents'=>100000,
        'stay_type'=>'Hospedagem','checkout_date'=>date('Y-m-d')];
    [$status,$reply] = $mcp($tokenB, $call('checkout', $checkout));
    $ok($status === 200 && !empty($reply['result']['isError']), 'MCP gravou checkout de outro hotel.');
    [$status,$reply] = $mcp($tokenA, $call('checkout', $checkout));
    $credit = $reply['result']['structuredContent'] ?? [];
    $ok($status === 200 && ($credit['cashback_cents'] ?? 0) === 5000, 'Checkout MCP falhou.');
    [$status,$reply] = $mcp($tokenA, $call('checkout', $checkout));
    $ok($status === 200 && ($reply['result']['structuredContent']['stay_id'] ?? 0) === $credit['stay_id'], 'Checkout MCP duplicado.');
    [$status,$reply] = $mcp($tokenA, $call('balance', ['customer_id'=>$mcpA]));
    $ok($status === 200 && ($reply['result']['structuredContent']['balance_cents'] ?? -1) === 5000 &&
        ($reply['result']['structuredContent']['points'] ?? -1) === 2000, 'Saldo ou pontos MCP incorretos.');
    [$status,$reply] = $mcp($tokenB, $call('checkout', array_merge($checkout, ['customer_id'=>$mcpB])));
    $ok($status === 200 && ($reply['result']['structuredContent']['cashback_cents'] ?? 0) === 5000,
        'Referência de checkout MCP não foi isolada por hotel.');
    $redeem = ['customer_id'=>$mcpA,'cashback_cents'=>1000,'purchase_cents'=>100000,'reference'=>'Compra MCP','request_id'=>'mcp:redeem'];
    [$status,$reply] = $mcp($tokenA, $call('redeem', $redeem));
    $entry = $reply['result']['structuredContent']['ledger_id'] ?? 0;
    $ok($status === 200 && $entry > 0, 'Resgate MCP falhou.');
    [$status,$reply] = $mcp($tokenA, $call('redeem', $redeem));
    $ok($status === 200 && ($reply['result']['structuredContent']['ledger_id'] ?? 0) === $entry, 'Resgate MCP duplicado.');
    [$status,$reply] = $mcp($tokenB, $call('redeem', $redeem));
    $ok($status === 200 && !empty($reply['result']['isError']), 'MCP resgatou saldo de outro hotel.');
    executeSql($da, 'UPDATE lots SET expires_at=? WHERE customer_id=?', ['2000-01-01 00:00:00', $mcpA]);
    $ledgerBefore = (int) queryOne($da, 'SELECT COUNT(*) AS n FROM ledger')['n'];
    [$status,$reply] = $mcp($tokenA, $call('balance', ['customer_id'=>$mcpA]));
    $ok($status === 200 && ($reply['result']['structuredContent']['balance_cents'] ?? -1) === 0 &&
        (int) queryOne($da, 'SELECT COUNT(*) AS n FROM ledger')['n'] === $ledgerBefore,
        'Consulta MCP alterou lançamentos de créditos expirados.');
    [$status,$reply] = $mcp($oldToken, $call('balance', ['customer_id'=>$mcpB]));
    $ok($status === 200 && !empty($reply['result']['isError']), 'MCP ignorou escopo do token.');
    $tokenBRecord = integrationTokenFromRequest($platform, ['HTTP_AUTHORIZATION'=>'Bearer ' . $tokenB]);
    revokeIntegrationToken($platform, $b['id'], $tokenBRecord['id']);
    [$status] = $mcp($tokenB, $rpc('tools/list'));
    $ok($status === 401, 'MCP aceitou token revogado.');
    // Exercise the remaining tenant workflows on the shared schema.
    $uid = (int) queryOne($da, 'SELECT id FROM users LIMIT 1')['id'];
    $service->survey($customer, (int) $stay['id'], 9, 'Ótimo');
    $ok((int) queryOne($da, 'SELECT COUNT(*) AS n FROM surveys')['n'] === 2 &&
        (int) queryOne($dbB, 'SELECT COUNT(*) AS n FROM surveys')['n'] === 0, 'Pesquisa cruzou hotéis.');
    executeSql($da, 'UPDATE settings SET points_per_real=2 WHERE id=1');
    $service->checkout($customer, 'RES-PONTOS', 100000, 'Hospedagem', date('Y-m-d'));
    $ok(pointBalance($da, $customer) === 2000, 'Pontos MySQL incorretos.');
    savePointReward($da, ['name'=>'Café','cost'=>'1500','stock'=>'1'], $uid, null);
    $rewardId = (int) queryOne($da, 'SELECT id FROM point_rewards WHERE name=?', ['Café'])['id'];
    $voucher = redeemPointReward($da, $customer, $rewardId, 'reward:mysql:1', $uid);
    changeVoucher($da, $voucher['code'], true, $uid);
    $ok(pointBalance($da, $customer) === 2000 && !queryOne($dbB, 'SELECT id FROM point_rewards LIMIT 1'),
        'Voucher ou isolamento de pontos incorreto.');
    $pms = integrationSyncCustomer($da, ['external_id'=>'pms:mysql:1','name'=>'Pessoa PMS','email'=>'pms@example.com']);
    executeSql($da, 'UPDATE customers SET email_opt_in=1 WHERE id=?', [$pms]);
    executeSql($da, "UPDATE notification_templates SET enabled=1 WHERE event='prearrival' AND channel='email'");
    saveReservation($da, ['external_id'=>'pms:res:1','customer_id'=>$pms,'arrival_date'=>date('Y-m-d'),'status'=>'confirmed']);
    queueScheduled($da);
    $ok(processOutbox($da, 100, static fn() => null)['sent'] >= 1 &&
        (int) queryOne($dbB, 'SELECT COUNT(*) AS n FROM reservations')['n'] === 1, 'Fila ou reserva cruzou hotéis.');
    foreach (['UPDATE customers SET tenant_id=? WHERE id=?', 'SELECT * FROM customers; DELETE FROM customers'] as $sql) {
        $rejected = false;
        try { $da->prepare($sql); } catch (RuntimeException $e) { $rejected = true; }
        $ok($rejected, 'Consulta reservada foi aceita.');
    }
    echo "MySQL, $checks verificações aprovadas.\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'MySQL falhou: ' . $e->getMessage() . PHP_EOL);
    if (getenv('CASHPLUS_TEST_TRACE') === '1') {
        foreach ($e->getTrace() as $f) fwrite(STDERR, ($f['file'] ?? '') . ':' . ($f['line'] ?? '') . ' ' . ($f['function'] ?? '') . PHP_EOL);
    }
    $exit = 1;
} finally {
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    // The database was confirmed empty before the test. Remove only Multicash tables.
    $raw->nativeExec('SET FOREIGN_KEY_CHECKS=0');
    try {
        foreach ($raw->nativeQuery('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
            if (preg_match('/^cp_(?:p_|s_|[ta]_(?:[a-f0-9]{32}|legacy)_|schema_versions$)/D', $table)) {
                $raw->nativeExec('DROP TABLE ' . mysqlIdentifier($table));
            }
        }
    } finally { $raw->nativeExec('SET FOREIGN_KEY_CHECKS=1'); }
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($testDir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) {
        if ($file->isDir()) @rmdir($file->getPathname()); else @unlink($file->getPathname());
    }
    @rmdir($testDir);
}
exit($exit);
