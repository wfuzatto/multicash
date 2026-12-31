<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once dirname(__DIR__) . '/app/admin.php';
require_once dirname(__DIR__) . '/app/worker.php';
require_once dirname(__DIR__) . '/app/reports.php';
require_once dirname(__DIR__) . '/app/commercial.php';
require_once dirname(__DIR__) . '/app/integration_operations.php';

$passed = 0;
$failed = 0;
function same(mixed $expected, mixed $actual): void
{
    if ($expected !== $actual) {
        throw new RuntimeException('Esperado ' . var_export($expected, true) . ', recebido ' . var_export($actual, true));
    }
}
function invalid(callable $fn): void
{
    try {
        $fn();
    } catch (ValidationException $e) {
        return;
    }
    throw new RuntimeException('Era esperada uma validação.');
}
function testCase(string $name, callable $fn): void
{
    global $passed, $failed;
    try {
        $fn();
        $passed++;
        echo "OK $name\n";
    } catch (Throwable $e) {
        $failed++;
        echo "FALHOU $name: " . $e->getMessage() . "\n";
    }
}
function fixture(): array
{
    $db = connectDatabase(':memory:');
    createUser($db, ['name' => 'Admin','email' => 'admin@example.com','password' => 'senha-de-teste-123'], null, true);
    $service = new Loyalty($db);
    $id = $service->saveCustomer(['name' => 'Cliente Teste', 'cpf' => '529.982.247-25',
        'email' => 'teste@example.com', 'phone' => '(35) 99999-1234', 'email_opt_in' => 1, 'wa_opt_in' => 1]);
    return [$db,$service,$id];
}

testCase('validação de valores e documentos', function () {
    same(12345, decimalScaled('123,45', 999999));
    same(500, decimalScaled('5.00', 10000));
    same('52998224725', cpfNumber('529.982.247-25'));
    same('5535999991234', phoneNumber('(35) 99999-1234'));
    invalid(fn() => cpfNumber('11111111111'));
    invalid(fn() => decimalScaled('1.234', 999999));
    invalid(fn() => validDay('2026-02-30'));
});
testCase('cadastro e duplicidade', function () {
    [$db,$s,$id] = fixture();
    same(1, $id);
    invalid(fn() => $s->saveCustomer(['name' => 'Outro', 'cpf' => '52998224725']));
    $s->saveCustomer(['name' => 'Nome atualizado', 'cpf' => '52998224725'], $id);
    same('Nome atualizado', queryOne($db, 'SELECT name FROM customers WHERE id=?', [$id])['name']);
});

testCase('sincronização de cliente PMS sem crédito ou consentimento implícito', function () {
    [$db,$service,$existing] = fixture();
    $id = integrationSyncCustomer($db, ['external_id'=>'desbravador:1:20','name'=>'Pessoa Teste',
        'email'=>'pessoa@example.com','email_opt_in'=>1,'wa_opt_in'=>1]);
    $row = queryOne($db, 'SELECT * FROM customers WHERE id=?', [$id]);
    same(0, (int) $row['email_opt_in']);
    same(0, (int) $row['wa_opt_in']);
    same($id, integrationSyncCustomer($db, ['external_id'=>'desbravador:1:20','name'=>'Pessoa Teste']));
    executeSql($db, 'UPDATE customers SET email_opt_in=1,wa_opt_in=1,phone=? WHERE id=?', ['5535999991234',$id]);
    integrationSyncCustomer($db, ['external_id'=>'desbravador:1:20','name'=>'Nome alterado','email'=>'novo@example.com']);
    $row = queryOne($db, 'SELECT * FROM customers WHERE id=?', [$id]);
    same('Nome alterado', $row['name']);
    same('5535999991234', $row['phone']);
    same(0, (int) $row['email_opt_in']);
    same(1, (int) $row['wa_opt_in']);
    invalid(fn() => integrationSyncCustomer($db, ['external_id'=>'desbravador:1:20','cpf'=>'52998224725']));
    invalid(fn() => integrationSyncCustomer($db, ['external_id'=>'desbravador:1:21']));
    invalid(fn() => integrationSyncCustomer($db, ['external_id'=>'desbravador:1:20','email'=>'invalido']));
    integrationSyncCustomer($db, ['external_id'=>'desbravador:1:20','cpf'=>'11144477735']);
    invalid(fn() => integrationSyncCustomer($db, ['external_id'=>'desbravador:1:20','cpf'=>'12345678909']));
    same(0, (int) queryOne($db, 'SELECT COUNT(*) AS n FROM ledger')['n']);
});
testCase('checkout idempotente e saldo', function () {
    [$db,$s,$id] = fixture();
    $stay = $s->checkout($id, 'RES-1', 100000, 'Hospedagem', date('Y-m-d'));
    same(5000, (int) $stay['credit_cents']);
    same(5000, $s->balance($id));
    same((int) $stay['id'], (int) $s->checkout($id, 'RES-1', 100000, 'hospedagem', date('Y-m-d'))['id']);
    invalid(fn() => $s->checkout($id, 'RES-1', 100001, 'hospedagem', date('Y-m-d')));
    invalid(fn() => $s->checkout($id, 'RES-2', 100000, 'hospedagem', '2099-01-01'));
    same(1, (int) queryOne($db, 'SELECT COUNT(*) AS n FROM ledger')['n']);
});
testCase('prioridade de categoria e tipo', function () {
    [$db,$s,$id] = fixture();
    saveCategory($db, ['name' => 'Premium'], 1);
    $cat = (int) queryOne($db, 'SELECT id FROM categories')['id'];
    $s->saveCustomer(['name' => 'Cliente', 'category_id' => $cat], $id);
    saveRule($db, ['name' => 'Categoria', 'category_id' => $cat, 'rate' => '7'], 1, null);
    saveRule($db, ['name' => 'Tipo', 'stay_type' => 'Pacote', 'rate' => '8'], 1, null);
    saveRule($db, ['name' => 'Ambos', 'category_id' => $cat, 'stay_type' => 'Pacote', 'rate' => '10'], 1, null);
    same(10000, (int) $s->checkout($id, 'A', 100000, 'Pacote', date('Y-m-d'))['credit_cents']);
    same(7000, (int) $s->checkout($id, 'B', 100000, 'Outro', date('Y-m-d'))['credit_cents']);
});
testCase('limites, resgate e estorno', function () {
    [$db,$s,$id] = fixture();
    $stay = $s->checkout($id, 'R1', 100000, 'Hospedagem', date('Y-m-d'));
    invalid(fn() => $s->redeem($id, 5001, 10000, 'Compra', 'x'));
    $debit = $s->redeem($id, 2000, 10000, 'Compra', 'redeem1');
    same(3000, $s->balance($id));
    same($debit, $s->redeem($id, 2000, 10000, 'Compra', 'redeem1'));
    invalid(fn() => $s->redeem($id, 2000, 11000, 'Compra', 'redeem1'));
    invalid(fn() => $s->reverse((int) $stay['ledger_id']));
    $s->reverse($debit);
    same(5000, $s->balance($id));
    invalid(fn() => $s->reverse($debit));
    $s->reverse((int) $stay['ledger_id']);
    same(0, $s->balance($id));
});
testCase('limites de compra e mínimo', function () {
    [$db,$s,$id] = fixture();
    $s->checkout($id, 'R1', 100000, 'Hospedagem', date('Y-m-d'));
    executeSql($db, 'UPDATE settings SET min_redeem_cents=6000 WHERE id=1');
    invalid(fn() => $s->redeem($id, 1000, 10000, 'C', 'a'));
    executeSql($db, 'UPDATE settings SET min_redeem_cents=0,max_redeem_cents=1500,purchase_limit_bps=2000 WHERE id=1');
    invalid(fn() => $s->redeem($id, 1600, 10000, 'C', 'b'));
    invalid(fn() => $s->redeem($id, 1100, 5000, 'C', 'c'));
    same(5000, $s->balance($id));
});
testCase('pontos, catálogo, voucher e cancelamento', function () {
    [$db,$s,$id] = fixture();
    executeSql($db, 'UPDATE settings SET points_per_real=2 WHERE id=1');
    $stay = $s->checkout($id, 'R1', 100000, 'Hotel', date('Y-m-d'));
    same(2000, pointBalance($db, $id));
    savePointReward($db, ['name' => 'Café','cost' => '1500','stock' => '1'], 1, null);
    $v = redeemPointReward($db, $id, 1, 'key1', 1);
    same(500, pointBalance($db, $id));
    same($v['code'], redeemPointReward($db, $id, 1, 'key1', 1)['code']);
    invalid(fn() => $s->cancelStay((int) $stay['id']));
    changeVoucher($db, $v['code'], true, 1);
    same(2000, pointBalance($db, $id));
    $v = redeemPointReward($db, $id, 1, 'key2', 1);
    changeVoucher($db, $v['code'], false, 1);
    invalid(fn() => changeVoucher($db, $v['code'], true, 1));
    same(500, pointBalance($db, $id));
    executeSql($db, 'UPDATE settings SET points_per_real=0 WHERE id=1');
    $zero = $s->checkout($id, 'R2', 10000, 'Hotel', date('Y-m-d'));
    $s->cancelStay((int) $zero['id']);
    invalid(fn() => $s->checkout($id, 'R2', 10000, 'Hotel', date('Y-m-d')));
});
testCase('indicação gera bônus uma vez no cadastro', function () {
    [$db,$s,$id] = fixture();
    executeSql($db, 'UPDATE settings SET referral_cents=2500 WHERE id=1');
    $s->saveCustomer(['name' => 'Indicado','referred_by' => $id]);
    same(2500, $s->balance($id));
    same(1, (int) queryOne($db, "SELECT COUNT(*) AS n FROM ledger WHERE kind='credit'")['n']);
});
testCase('expiração e alocação por vencimento', function () {
    [$db,$s,$id] = fixture();
    $s->checkout($id, 'R1', 100000, 'A', date('Y-m-d'));
    $s->checkout($id, 'R2', 100000, 'A', date('Y-m-d'));
    $lots = queryRows($db, 'SELECT id FROM lots ORDER BY id');
    executeSql($db, 'UPDATE lots SET expires_at=? WHERE id=?', [gmdate('Y-m-d H:i:s', time() - 10),$lots[0]['id']]);
    same(5000, $s->balance($id));
    same(5000, $s->balance($id));
    same(1, (int) queryOne($db, "SELECT COUNT(*) AS n FROM ledger WHERE kind='expire'")['n']);
    $s->redeem($id, 1000, 10000, 'C', 'z');
    same(4000, $s->balance($id));
});
testCase('pesquisa única e vínculo ao cliente', function () {
    [$db,$s,$id] = fixture();
    $stay = $s->checkout($id, 'R1', 100000, 'A', date('Y-m-d'));
    $other = $s->saveCustomer(['name' => 'Outro']);
    invalid(fn() => $s->survey($other, (int) $stay['id'], 10, ''));
    $s->survey($id, (int) $stay['id'], 9, 'Ótimo');
    invalid(fn() => $s->survey($id, (int) $stay['id'], 8, ''));
    same(100.0, hotelMetrics($db, date('Y-m-d'))['nps']);
});
testCase('notificações, fila e reprocessamento', function () {
    [$db,$s,$id] = fixture();
    executeSql($db, "UPDATE notification_templates SET enabled=1 WHERE event IN ('credit','survey') AND channel='email'");
    $s->checkout($id, 'R1', 100000, 'A', date('Y-m-d'));
    same(2, (int) queryOne($db, 'SELECT COUNT(*) AS n FROM outbox')['n']);
    $sent = [];
    $result = processOutbox($db, 10, function ($settings,$job,$payload) use (&$sent) {
        $sent[] = $payload['event'];
    });
    same(1, $result['sent']);
    same(['credit'], $sent);
    same(0, processOutbox($db, 10, fn() => null)['sent']);
    same(['Olá {{1}}, {{2}}', ['Ana','R$ 1,00']], whatsappFormat('Olá {nome}, {valor}', ['nome' => 'Ana','valor' => 'R$ 1,00']));
    invalid(fn() => validateTemplate('Olá {inexistente}'));
});
testCase('consentimento impede envio e pode ser revogado', function () {
    [$db,$s,$id] = fixture();
    executeSql($db, "UPDATE notification_templates SET enabled=1 WHERE event='credit' AND channel='email'");
    $s->checkout($id, 'R1', 100000, 'A', date('Y-m-d'));
    executeSql($db, 'UPDATE customers SET email_opt_in=0 WHERE id=?', [$id]);
    $sent = 0;
    processOutbox($db, 10, function () use (&$sent) { $sent++; });
    same(0, $sent);
    same('skipped', queryOne($db, 'SELECT status FROM outbox')['status']);
    $s->checkout($id, 'R2', 100000, 'A', date('Y-m-d'));
    same(2, (int) queryOne($db, "SELECT COUNT(*) AS n FROM outbox WHERE status='skipped'")['n']);
});

testCase('contato alterado impede envio antigo mesmo após novo consentimento', function () {
    [$db,$service] = fixture();
    $id = integrationSyncCustomer($db, ['external_id'=>'pms:1','name'=>'Pessoa','email'=>'antigo@example.com']);
    executeSql($db, 'UPDATE customers SET email_opt_in=1 WHERE id=?', [$id]);
    executeSql($db, "UPDATE notification_templates SET enabled=1 WHERE event='credit' AND channel='email'");
    $service->checkout($id, 'PMS-STA1', 100000, 'Hotel', date('Y-m-d'));
    integrationSyncCustomer($db, ['external_id'=>'pms:1','email'=>'novo@example.com']);
    executeSql($db, 'UPDATE customers SET email_opt_in=1 WHERE id=?', [$id]);
    same(0, processOutbox($db, 10, fn() => null)['sent']);
    same('skipped', queryOne($db, "SELECT status FROM outbox WHERE channel='email'")['status']);
});
testCase('migração preserva o histórico e bloqueia envios antigos', function () {
    $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $db->exec("CREATE TABLE customers(id INTEGER PRIMARY KEY,email TEXT,phone TEXT);
        INSERT INTO customers VALUES(1,'a@example.com','5535999999999');
        CREATE TABLE outbox(id INTEGER PRIMARY KEY,event_key TEXT,channel TEXT,recipient TEXT,payload TEXT,
            available_at TEXT,status TEXT,attempts INTEGER,lease_until TEXT,last_error TEXT,sent_at TEXT);
        CREATE INDEX outbox_ready ON outbox(status,available_at);
        INSERT INTO outbox VALUES(1,'credit:1','email','a@example.com','{}','2026-01-01','pending',0,NULL,NULL,NULL);
        PRAGMA user_version=1;");
    atomic($db, fn() => $db->exec(file_get_contents(dirname(__DIR__) . '/app/migrate-2.sql')));
    same(2, (int) $db->query('PRAGMA user_version')->fetchColumn());
    same('skipped', queryOne($db, 'SELECT status FROM outbox')['status']);
    same(1, (int) queryOne($db, 'SELECT customer_id FROM outbox')['customer_id']);
});
testCase('sorteio, campanha e métricas', function () {
    [$db,$s,$id] = fixture();
    executeSql($db, "UPDATE notification_templates SET enabled=1 WHERE event IN ('draw','campaign') AND channel='email'");
    $s->checkout($id, 'R1', 100000, 'A', date('Y-m-d', time() - 86400));
    $draw = $s->draw('Prêmio', date('Y-m-d', time() - 86400), date('Y-m-d'), 1, null);
    same(1, (int) queryOne($db, 'SELECT SUM(winner) AS n FROM draw_members WHERE draw_id=?', [$draw])['n']);
    invalid(fn() => $s->draw('Prêmio', date('Y-m-d'), date('Y-m-d'), 1, null));
    executeSql($db, "INSERT INTO campaigns(title,message,scheduled_at,cost_cents,status) VALUES ('Campanha','Olá',?,1000,'scheduled')", [utcNow()]);
    $campaign = (int) $db->lastInsertId();
    queueScheduled($db);
    queueScheduled($db);
    same(1, (int) queryOne($db, "SELECT COUNT(*) AS n FROM outbox WHERE event_key LIKE 'campaign:%'")['n']);
    $s->checkout($id, 'R2', 100000, 'A', date('Y-m-d'), $campaign);
    $m = hotelMetrics($db, date('Y-m-d', time() - 86400));
    same(2, $m['visits']);
    same(100.0, $m['return_rate']);
    same(200000, $m['revenue']);
    same(1566.7, campaignMetrics($db, $campaign)['roi']);
});
testCase('autenticação e primeira configuração', function () {
    $db = connectDatabase(':memory:');
    $data = ['name' => 'Admin','email' => 'admin@example.com','password' => 'uma-senha-longa-123'];
    createUser($db, $data, null, true);
    invalid(fn() => createUser($db, $data, null, true));
    same(null, authenticate($db, $data['email'], 'errada', '127.0.0.1'));
    same('admin', authenticate($db, $data['email'], $data['password'], '127.0.0.1')['role']);
});
testCase('pré-chegada respeita alterações e evita duplicidade', function () {
    [$db,$s,$id] = fixture();
    executeSql($db, "UPDATE notification_templates SET enabled=1 WHERE event='prearrival' AND channel='email'");
    $data = ['external_id' => 'RES-1','customer_id' => $id,'arrival_date' => date('Y-m-d', time() + 86400),'status' => 'confirmed'];
    $r = saveReservation($db, $data);
    same(1, (int) $r['revision']);
    queueScheduled($db);
    queueScheduled($db);
    same(1, (int) queryOne($db, "SELECT COUNT(*) AS n FROM outbox WHERE status='pending'")['n']);
    $data['arrival_date'] = date('Y-m-d');
    saveReservation($db, $data);
    same('skipped', queryOne($db, 'SELECT status FROM outbox')['status']);
    queueScheduled($db);
    $sent = [];
    processOutbox($db, 10, function ($settings,$job,$payload) use (&$sent) { $sent[] = $payload['event']; });
    same(['prearrival'], $sent);
    $data['status'] = 'cancelled';
    saveReservation($db, $data);
    $data['status'] = 'confirmed';
    saveReservation($db, $data);
    queueScheduled($db);
    same(0, processOutbox($db, 10, fn() => null)['sent']);
    $data['external_id'] = 'RES-2';
    $data['arrival_date'] = date('Y-m-d', time() + 10 * 86400);
    saveReservation($db, $data);
    queueScheduled($db);
    same(0, processOutbox($db, 10, fn() => null)['sent']);
});
testCase('pré-chegada reavalia consentimento e contato', function () {
    [$db,$s,$id] = fixture();
    executeSql($db, "UPDATE notification_templates SET enabled=1 WHERE event='prearrival' AND channel='email'");
    executeSql($db, 'UPDATE customers SET email_opt_in=0 WHERE id=?', [$id]);
    saveReservation($db, ['external_id' => 'R','customer_id' => $id,'arrival_date' => date('Y-m-d'),'status' => 'confirmed']);
    queueScheduled($db);
    same('skipped', queryOne($db, 'SELECT status FROM outbox')['status']);
    executeSql($db, 'UPDATE customers SET email_opt_in=1 WHERE id=?', [$id]);
    queueScheduled($db);
    executeSql($db, "UPDATE customers SET email='novo@example.com' WHERE id=?", [$id]);
    same(0, processOutbox($db, 10, fn() => null)['sent']);
    queueScheduled($db);
    same(1, processOutbox($db, 10, fn() => null)['sent']);
    same('novo@example.com', queryOne($db, 'SELECT recipient FROM outbox')['recipient']);
});
testCase('análise de textos e importação idempotente', function () {
    [$db,$s,$id] = fixture();
    same('negativo', classifyReview('Não gostei do quarto')['sentiment']);
    same('misto', classifyReview('Quarto limpo, atendimento ruim')['sentiment']);
    same('sem_texto', classifyReview('')['sentiment']);
    same('indefinido', classifyReview('Café da manhã às oito')['sentiment']);
    $csv = "source;external_id;review_date;rating;body\nGoogle;G1;" . date('Y-m-d') . ";4;Quarto limpo\n";
    for ($i = 0; $i < 2; $i++) {
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $csv); rewind($stream);
        same(1, importReviews($db, $stream, 1));
        fclose($stream);
    }
    same(1, (int) queryOne($db, 'SELECT COUNT(*) AS n FROM external_reviews')['n']);
    saveReview($db, ['source' => 'Booking','external_id' => 'B1','review_date' => date('Y-m-d'),
        'rating' => 8.7,'rating_scale' => 10,'body' => 'Café ótimo']);
    $booking = queryOne($db, "SELECT * FROM external_reviews WHERE source='booking'");
    same(870, (int) $booking['rating_hundredths']);
    same(10, (int) $booking['rating_scale']);
    invalid(fn() => saveReview($db, ['source' => 'Google','external_id' => 'G2','review_date' => date('Y-m-d'),
        'rating' => 6,'rating_scale' => 5]));
    $stay = $s->checkout($id, 'RES', 100000, 'Hotel', date('Y-m-d'));
    $s->survey($id, (int) $stay['id'], 8, 'Atendimento ruim');
    $insights = reviewInsights($db, date('Y-m-d'));
    same(2, $insights['counts']['positivo']);
    same(1, $insights['counts']['negativo']);
    same(1, $insights['topics']['Limpeza']);
    $stream = fopen('php://memory', 'r+');
    fwrite($stream, $csv . "Google;G2;" . date('Y-m-d') . ";9;Ruim\n"); rewind($stream);
    invalid(fn() => importReviews($db, $stream, 1));
    fclose($stream);
    same(2, (int) queryOne($db, 'SELECT COUNT(*) AS n FROM external_reviews')['n']);
});
testCase('migração da versão 3 preserva dados', function () {
    [$db,$s,$id] = fixture();
    $db->exec("DROP TABLE reservations; DROP TABLE external_reviews; ALTER TABLE settings DROP COLUMN prearrival_days;
        DELETE FROM notification_templates WHERE event='prearrival'; PRAGMA user_version=3;");
    atomic($db, fn() => $db->exec(file_get_contents(dirname(__DIR__) . '/app/migrate-4.sql')));
    same(4, (int) $db->query('PRAGMA user_version')->fetchColumn());
    same($id, (int) queryOne($db, 'SELECT id FROM customers')['id']);
    same(2, (int) queryOne($db, 'SELECT prearrival_days FROM settings')['prearrival_days']);
});
testCase('migração da versão 4 preserva notas', function () {
    $db = connectDatabase(':memory:');
    $db->exec("DROP TABLE external_reviews;
        CREATE TABLE external_reviews(id INTEGER PRIMARY KEY AUTOINCREMENT,source TEXT NOT NULL,external_id TEXT NOT NULL,
        review_date TEXT NOT NULL,rating INTEGER NOT NULL,body TEXT NOT NULL,updated_at TEXT NOT NULL,UNIQUE(source,external_id));
        INSERT INTO external_reviews VALUES(1,'google','G1','2026-01-01',4,'Bom','2026-01-01'); PRAGMA user_version=4;");
    atomic($db, fn() => $db->exec(file_get_contents(dirname(__DIR__) . '/app/migrate-5.sql')));
    same(5, (int) $db->query('PRAGMA user_version')->fetchColumn());
    same(400, (int) queryOne($db, 'SELECT rating_hundredths FROM external_reviews')['rating_hundredths']);
});
testCase('solicitações comerciais validam consentimento e evitam duplicidade', function () {
    $db = connectDatabase(':memory:');
    $data = ['name' => 'Contato','hotel' => 'Hotel','email' => 'Contato@Example.com','phone' => '(35) 99999-1234','consent' => '1'];
    invalid(fn() => saveCommercialRequest($db, array_diff_key($data, ['consent' => true])));
    invalid(fn() => saveCommercialRequest($db, array_replace($data, ['email' => 'inválido'])));
    saveCommercialRequest($db, $data);
    saveCommercialRequest($db, $data);
    saveCommercialRequest($db, ['website' => 'spam']);
    $rows = queryRows($db, 'SELECT * FROM commercial_requests');
    same(1, count($rows));
    same('contato@example.com', $rows[0]['email']);
    same('new', $rows[0]['status']);
});
testCase('migração da versão 5 preserva o programa', function () {
    $path = tempnam(dirname(__DIR__) . '/storage', 'migration-test-');
    if ($path === false) throw new RuntimeException('Arquivo temporário indisponível.');
    try {
        $db = connectDatabase($path);
        createUser($db, ['name' => 'Admin','email' => 'admin@example.com','password' => 'senha-de-teste-123'], null, true);
        $db->exec('ALTER TABLE customers DROP COLUMN sex;
            ALTER TABLE settings DROP COLUMN survey_intro; ALTER TABLE settings DROP COLUMN survey_question;
            ALTER TABLE settings DROP COLUMN survey_comment_label; ALTER TABLE settings DROP COLUMN wa_app_id;
            ALTER TABLE settings DROP COLUMN wa_config_id; ALTER TABLE settings DROP COLUMN wa_app_secret;
            DROP TABLE commercial_requests; ALTER TABLE categories DROP COLUMN min_nights; ALTER TABLE cashback_rules DROP COLUMN starts_on; ALTER TABLE cashback_rules DROP COLUMN ends_on; ALTER TABLE stays DROP COLUMN arrival_date; ALTER TABLE stays DROP COLUMN reservation_external_id; ALTER TABLE settings DROP COLUMN survey_questions; ALTER TABLE surveys DROP COLUMN answers_json; PRAGMA user_version=5;');
        $db = null;
        $db = connectDatabase($path);
        same(10, (int) $db->query('PRAGMA user_version')->fetchColumn());
        same('Admin', queryOne($db, 'SELECT name FROM users')['name']);
        same(0, count(queryRows($db, 'SELECT * FROM commercial_requests')));
    } finally {
        $db = null;
        foreach ([$path, $path . '-wal', $path . '-shm'] as $file) if (is_file($file)) @unlink($file);
    }
});
testCase('Configuração nova tem prioridade e mantém compatibilidade', function (): void {
    $old = getenv('CASHPLUS_QA_SETTING');
    $new = getenv('MULTICASH_QA_SETTING');
    try {
        putenv('CASHPLUS_QA_SETTING=legacy');
        putenv('MULTICASH_QA_SETTING');
        same('legacy', multicashEnv('QA_SETTING'));
        putenv('MULTICASH_QA_SETTING=current');
        same('current', multicashEnv('QA_SETTING'));
    } finally {
        $old === false ? putenv('CASHPLUS_QA_SETTING') : putenv('CASHPLUS_QA_SETTING=' . $old);
        $new === false ? putenv('MULTICASH_QA_SETTING') : putenv('MULTICASH_QA_SETTING=' . $new);
    }
});

testCase('Migração da marca preserva nomes personalizados', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'multicash-');
    try {
        $db = connectDatabase($path);
        $db->exec("ALTER TABLE categories DROP COLUMN min_nights; ALTER TABLE cashback_rules DROP COLUMN starts_on; ALTER TABLE cashback_rules DROP COLUMN ends_on; ALTER TABLE stays DROP COLUMN arrival_date; ALTER TABLE stays DROP COLUMN reservation_external_id; ALTER TABLE settings DROP COLUMN survey_questions; ALTER TABLE surveys DROP COLUMN answers_json; UPDATE settings SET program_name='Cashplus Hotel' WHERE id=1; PRAGMA user_version=7");
        $db = null;
        $db = connectDatabase($path);
        same('Multicash Hotel', queryOne($db, 'SELECT program_name FROM settings WHERE id=1')['program_name']);
        $db->exec("ALTER TABLE categories DROP COLUMN min_nights; ALTER TABLE cashback_rules DROP COLUMN starts_on; ALTER TABLE cashback_rules DROP COLUMN ends_on; ALTER TABLE stays DROP COLUMN arrival_date; ALTER TABLE stays DROP COLUMN reservation_external_id; ALTER TABLE settings DROP COLUMN survey_questions; ALTER TABLE surveys DROP COLUMN answers_json; UPDATE settings SET program_name='Programa próprio' WHERE id=1; PRAGMA user_version=7");
        $db = null;
        $db = connectDatabase($path);
        same('Programa próprio', queryOne($db, 'SELECT program_name FROM settings WHERE id=1')['program_name']);
    } finally {
        $db = null;
        foreach ([$path, $path . '-wal', $path . '-shm'] as $file) if (is_file($file)) @unlink($file);
    }
});

require_once __DIR__ . '/corrections.php';
require_once __DIR__ . '/survey_dashboard.php';
require_once __DIR__ . '/stay_programs.php';
echo "\n$passed aprovados, $failed falhas.\n";
exit($failed ? 1 : 0);
