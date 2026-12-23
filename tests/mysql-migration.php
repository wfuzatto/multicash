<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__) . '/app/mysql-migration.php';

if (getenv('CASHPLUS_TEST_MYSQL') !== '1' ||
    !preg_match('/^cashplus_test_[a-z0-9_]+$/D', (string) (mysqlConfig()['database'] ?? '')) ||
    !in_array(strtolower((string) (mysqlConfig()['host'] ?? '')), ['127.0.0.1','localhost'], true)) {
    fwrite(STDERR, "Use uma base MySQL local de teste.\n"); exit(1);
}
$raw = mysqlOpen('platform');
if ($raw->nativeQuery('SHOW TABLES')->fetchColumn() !== false) {
    fwrite(STDERR, "A base de teste precisa estar vazia.\n"); exit(1);
}
$dir = dirname(__DIR__) . '/storage/mysql-migration-test-' . bin2hex(random_bytes(8));
mkdir($dir, 0700);
putenv('CASHPLUS_PLATFORM_DB_PATH=' . $dir . '/platform.sqlite');
putenv('CASHPLUS_DB_PATH=' . $dir . '/legacy.sqlite');
putenv('CASHPLUS_MAINTENANCE_PATH=' . $dir . '/maintenance.flag');
putenv('CASHPLUS_MYSQL_CONFIG=' . $dir . '/mysql-config.php');
$exit = 0;
try {
    putenv('CASHPLUS_DB_DRIVER=sqlite');
    $legacy = connectDatabase();
    createUser($legacy, ['name'=>'Legado','email'=>'legacy@example.com','password'=>'senha-legado-teste'], null, true);
    $legacyCustomer = (new Loyalty($legacy, 1))->saveCustomer(['name'=>'Cliente legado']);
    $legacyKey = rotateApiKey($legacy, 1, false);
    $legacy = null;
    $platform = platformDatabase();
    $admin = createPlatformUser($platform, ['name'=>'Master','email'=>'master@example.com','password'=>'senha-master-teste']);
    $data = ['hotel'=>'Hotel A','name'=>'Administrador','email'=>'a@example.com','password'=>'senha-hotel-teste',
        'confirm'=>'senha-hotel-teste','plan'=>'completo'];
    $tenant = provisionTenant($platform, $data);
    changeSubscription($platform, $tenant['id'], 'approve', $admin);
    $hotel = activateTenant($tenant, $platform);
    $service = new Loyalty($hotel, 1);
    $customer = $service->saveCustomer(['name'=>'Cliente','email'=>'cliente@example.com']);
    $service->checkout($customer, 'RES-MIG', 100000, 'Hospedagem', date('Y-m-d'));
    $hotel = $platform = $service = null;
    migrateMulticashToMysql(false);
    putenv('CASHPLUS_DB_DRIVER=mysql');
    $platform = platformDatabase();
    $hotel = activateTenant($tenant, $platform);
    $balance = (new Loyalty($hotel))->balance($customer);
    if ($balance !== 5000 || count(matchingTenantAccounts($platform, 'a@example.com', 'senha-hotel-teste', '127.0.0.1')) !== 1 ||
        !password_verify('senha-master-teste', queryOne($platform, 'SELECT password_hash FROM platform_users WHERE id=?', [$admin])['password_hash'])) {
        throw new RuntimeException('Dados migrados divergentes.');
    }
    $old = platformTenant($platform, 'principal');
    $legacy = activateTenant($old, $platform);
    if (!queryOne($legacy, 'SELECT id FROM customers WHERE id=?', [$legacyCustomer]) ||
        queryOne($platform, 'SELECT tenant_id FROM platform_api_keys WHERE key_hash=?', [hash('sha256', $legacyKey)])['tenant_id'] !== 'legacy') {
        throw new RuntimeException('Legado não preservado.');
    }
    if (!is_file($dir . '/platform.sqlite') || !is_file($dir . '/tenants/' . $tenant['id'] . '.sqlite')) {
        throw new RuntimeException('Origem não preservada.');
    }
    echo "Migração SQLite para MySQL validada.\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Migração de teste falhou: ' . $e->getMessage() . PHP_EOL); $exit = 1;
} finally {
    $raw->nativeExec('SET FOREIGN_KEY_CHECKS=0');
    try {
        foreach ($raw->nativeQuery('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
            if (preg_match('/^cp_(?:p_|s_|[ta]_(?:[a-f0-9]{32}|legacy)_|schema_versions$)/D', $table)) {
                $raw->nativeExec('DROP TABLE ' . mysqlIdentifier($table));
            }
        }
    } finally { $raw->nativeExec('SET FOREIGN_KEY_CHECKS=1'); }
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) {
        if ($file->isDir()) @rmdir($file->getPathname()); else @unlink($file->getPathname());
    }
    @rmdir($dir);
}
exit($exit);
