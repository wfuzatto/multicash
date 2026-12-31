<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__) . '/app/tenancy.php';
require_once dirname(__DIR__) . '/app/mysql-archive.php';

if (getenv('CASHPLUS_TEST_MYSQL') !== '1' ||
    !preg_match('/^cashplus_test_[a-z0-9_]+$/D', (string) (mysqlConfig()['database'] ?? '')) ||
    !in_array(strtolower((string) (mysqlConfig()['host'] ?? '')), ['127.0.0.1','localhost'], true)) {
    fwrite(STDERR, "Use uma base MySQL local de teste.\n"); exit(1);
}
$raw = mysqlOpen('platform');
if ($raw->nativeQuery('SHOW TABLES')->fetchColumn() !== false) {
    fwrite(STDERR, "A base de teste precisa estar vazia.\n"); exit(1);
}
$dir = dirname(__DIR__) . '/storage/shared-test-' . bin2hex(random_bytes(8));
mkdir($dir, 0700);
putenv('CASHPLUS_PLATFORM_DB_PATH=' . $dir . '/platform.sqlite');
putenv('CASHPLUS_DB_DRIVER=mysql');
$exit = 0;
$check = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};
try {
    mysqlInstallSchema($raw);
    $ids = [str_repeat('a',32), str_repeat('b',32)];
    foreach ($ids as $i => $id) {
        $old = new MulticashMysql('tenant:' . $id, mysqlConfig(), true);
        mysqlInstallSchema($old);
        createUser($old, ['name'=>'Admin ' . $i,'email'=>"admin$i@example.com",'password'=>'senha-teste-123'], null, true);
        $service = new Loyalty($old, 1);
        $customer = $service->saveCustomer(['name'=>'Cliente ' . $i, 'email'=>'cliente@example.com']);
        $check($customer === 1, 'IDs legados deveriam coincidir.');
        // Seed the previous schema directly, without invoking the current checkout contract.
        executeSql($old, "INSERT INTO ledger(customer_id,kind,cents,description,created_at) VALUES (?,'credit',5000,?,?)",
            [$customer,'Checkout RES-1',utcNow()]);
        $ledger = (int) $old->lastInsertId();
        executeSql($old, 'INSERT INTO lots(customer_id,ledger_id,original,remaining,expires_at) VALUES (?,?,5000,5000,?)',
            [$customer,$ledger,gmdate('Y-m-d H:i:s', time()+86400*365)]);
        executeSql($old, 'INSERT INTO stays(external_id,customer_id,stay_type,total_cents,checkout_date,rate_bps,credit_cents,ledger_id,created_at)
            VALUES (?,?,?,?,?,500,5000,?,?)', ['RES-1',$customer,'hospedagem',100000,date('Y-m-d'),$ledger,utcNow()]);
        executeSql($raw, 'INSERT INTO tenants(id,slug,name,status,created_at) VALUES (?,?,?,?,?)',
            [$id, 'hotel-' . $i, 'Hotel ' . $i, 'active', utcNow()]);
        executeSql($raw, "INSERT INTO platform_subscriptions(tenant_id,plan_slug,status,created_at,activated_at)
            VALUES (?,'legacy','active',?,?)", [$id,utcNow(),utcNow()]);
        executeSql($raw, 'INSERT INTO platform_accounts(tenant_id,user_id,email) VALUES (?,?,?)',
            [$id,1,"admin$i@example.com"]);
    }
    $old = $service = null;
    // An invalid legacy reference must abort the copy and restore the old names.
    $raw->nativeExec('SET FOREIGN_KEY_CHECKS=0');
    $raw->nativeExec("UPDATE cp_t_{$ids[0]}_stays SET customer_id=999999");
    $raw->nativeExec('SET FOREIGN_KEY_CHECKS=1');
    $failed = false;
    try { mysqlEnsureSharedTenants($raw); } catch (Throwable $e) { $failed = true; }
    $check($failed, 'Referência inválida deveria impedir a migração.');
    $check((int) $raw->nativeQuery("SELECT COUNT(*) FROM cp_t_{$ids[0]}_stays")->fetchColumn() === 1,
        'A tabela original não foi recuperada após falha.');
    $raw->nativeExec("UPDATE cp_t_{$ids[0]}_stays SET customer_id=1");
    mysqlEnsureSharedTenants($raw);
    mysqlEnsureSharedTenants($raw);
    // Upgrade an existing shared installation without changing custom names.
    $raw->nativeExec("UPDATE cp_s_settings SET program_name='Cashplus Hotel' WHERE tenant_id='{$ids[0]}'");
    $raw->nativeExec("UPDATE cp_s_settings SET program_name='Programa personalizado' WHERE tenant_id='{$ids[1]}'");
    $raw->nativeExec("UPDATE cp_schema_versions SET version=1 WHERE scope='shared_schema'");
    mysqlInstallSharedSchema($raw);
    $check($raw->nativeQuery("SELECT program_name FROM cp_s_settings WHERE tenant_id='{$ids[0]}'")->fetchColumn() === 'Multicash Hotel',
        'Nome padrão não foi atualizado.');
    $check($raw->nativeQuery("SELECT program_name FROM cp_s_settings WHERE tenant_id='{$ids[1]}'")->fetchColumn() === 'Programa personalizado',
        'Nome personalizado foi alterado.');
    // An existing platform at version 3 must gain the public ID registry.
    $raw->nativeExec("DROP TABLE cp_p_platform_public_ids");
    $raw->nativeExec("UPDATE cp_schema_versions SET version=3 WHERE scope='platform'");
    mysqlInstallSchema($raw);
    PublicIds::useDatabase($raw);
    TenantContext::set(['id'=>$ids[0]]);
    $uuid = PublicIds::forRecord('customer', 1);
    $check(PublicIds::valid($uuid) && PublicIds::resolve('customer', $uuid) === 1, 'UUID MySQL inválido.');
    TenantContext::set(['id'=>$ids[1]]);
    $check(PublicIds::resolve('customer', $uuid) === null && PublicIds::forRecord('customer', 1) !== $uuid,
        'UUID MySQL cruzou hotéis.');
    TenantContext::set(null);
    foreach ($ids as $i => $id) {
        $db = mysqlOpen('tenant:' . $id);
        $check(queryOne($db, 'SELECT name FROM customers WHERE id=1')['name'] === 'Cliente ' . $i, 'Cliente legado divergente.');
        $check((new Loyalty($db))->balance(1) === 5000, 'Saldo legado divergente.');
        $check(tenantDatabaseExists(['id'=>$id], $raw), 'Hotel migrado indisponível.');
        $check((int) $raw->nativeQuery("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='cp_t_{$id}_customers'")->fetchColumn() === 0, 'Tabela antiga ainda gravável.');
        $check((int) $raw->nativeQuery("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='cp_a_{$id}_customers'")->fetchColumn() === 1, 'Arquivo de retorno ausente.');
    }
    $a = mysqlOpen('tenant:' . $ids[0]); $b = mysqlOpen('tenant:' . $ids[1]);
    executeSql($a, 'UPDATE customers SET name=? WHERE id=? OR id=?', ['Alterado',1,99]);
    $check(queryOne($b, 'SELECT name FROM customers WHERE id=1')['name'] === 'Cliente 1', 'UPDATE cruzou hotéis.');
    $check((int) queryOne($a, 'SELECT COUNT(*) AS n FROM stays s JOIN customers c ON c.id=s.customer_id')['n'] === 1,
        'JOIN cruzou hotéis.');
    $check((int) $raw->nativeQuery("SELECT COUNT(*) FROM cp_s_customers")->fetchColumn() === 2, 'Contagem compartilhada incorreta.');
    $key = random_bytes(SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES);
    $backup = mysqlArchiveRemove($raw, $dir, $key);
    $check(is_string($backup) && !mysqlArchiveTables($raw), 'Limpeza de arquivos antigos falhou.');
    $badKeyRejected = false;
    try { mysqlArchiveRead($backup, random_bytes(32)); } catch (Throwable $e) { $badKeyRejected = true; }
    $check($badKeyRejected, 'Backup aceitou chave incorreta.');
    mysqlArchiveRestore($raw, $backup, $key);
    $check(count(mysqlArchiveTables($raw)) > 0, 'Restauração não criou os arquivos.');
    $check((int) $raw->nativeQuery("SELECT COUNT(*) FROM cp_a_{$ids[0]}_customers")->fetchColumn() === 1,
        'Cliente não recuperado do backup.');
    $check((int) $raw->nativeQuery("SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME LIKE 'cp_a_%'
        AND REFERENCED_TABLE_NAME LIKE 'cp_t_%'")->fetchColumn() === 0, 'Referências do backup não foram restauradas.');
    $refused = false;
    try { mysqlArchiveRestore($raw, $backup, $key); } catch (Throwable $e) { $refused = true; }
    $check($refused, 'Restauração sobrescreveu tabelas existentes.');
    echo "Migração para tabelas compartilhadas validada.\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Migração compartilhada falhou: ' . $e->getMessage() . PHP_EOL);
    foreach ($e->getTrace() as $f) fwrite(STDERR, ($f['file'] ?? '') . ':' . ($f['line'] ?? '') . ' ' . ($f['function'] ?? '') . PHP_EOL);
    $exit = 1;
} finally {
    $raw->nativeExec('SET FOREIGN_KEY_CHECKS=0');
    try {
        foreach ($raw->nativeQuery('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
            if (preg_match('/^cp_(?:p_|s_|[ta]_(?:[a-f0-9]{32}|legacy)_|schema_versions$)/D', $table)) {
                $raw->nativeExec('DROP TABLE ' . mysqlIdentifier($table));
            }
        }
    } finally { $raw->nativeExec('SET FOREIGN_KEY_CHECKS=1'); }
    foreach (glob($dir . '/{cashplus,multicash}-archive-*.cpa', GLOB_BRACE) ?: [] as $file) @unlink($file);
    @rmdir($dir);
}
exit($exit);
