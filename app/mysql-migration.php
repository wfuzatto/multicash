<?php
declare(strict_types=1);

require_once __DIR__ . '/tenancy.php';

function mysqlMigrationDigest(array $row, array $columns): string
{
    $values = [];
    foreach ($columns as $c) {
        $value = $row[$c['name']];
        $values[] = $value === null ? null : (strtoupper($c['type']) === 'INTEGER' ? (int) $value : (string) $value);
    }
    return hash('sha256', json_encode($values, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), true);
}

function mysqlCopyScope(PDO $source, MulticashMysql $target, array $schema): array
{
    mysqlInstallSchema($target);
    $counts = [];
    $target->nativeExec('SET FOREIGN_KEY_CHECKS=0');
    try {
        $target->beginTransaction();
        try {
            foreach (array_keys($schema['tables']) as $table) {
                $target->exec('DELETE FROM ' . $table);
            }
            foreach ($schema['tables'] as $table => $definition) {
                $columns = $definition['columns'];
                // The immutable MySQL bootstrap snapshot predates additive SQLite migrations.
                $extra = [
                    'settings'=>['survey_questions'=>'TEXT'],
                    'surveys'=>['answers_json'=>'TEXT'],
                    'categories'=>['min_nights'=>'INTEGER'],
                    'cashback_rules'=>['starts_on'=>'TEXT','ends_on'=>'TEXT'],
                    'stays'=>['arrival_date'=>'TEXT','reservation_external_id'=>'TEXT'],
                ];
                foreach ($extra[$table] ?? [] as $name=>$type) {
                    if (!in_array($name, array_column($columns, 'name'), true)) $columns[] = ['name'=>$name,'type'=>$type];
                }
                $names = array_column($columns, 'name');
                $select = implode(',', array_map('mysqlIdentifier', $names));
                $insert = $target->prepare('INSERT INTO ' . $table . ' (' . $select . ') VALUES (' .
                    implode(',', array_fill(0, count($names), '?')) . ')');
                $digest = str_repeat("\0", 32);
                $count = 0;
                $rows = $source->query('SELECT * FROM "' . $table . '"');
                while ($row = $rows->fetch(PDO::FETCH_ASSOC)) {
                    $values = [];
                    foreach ($names as $name) $values[] = $row[$name];
                    $insert->execute($values);
                    $digest = $digest ^ mysqlMigrationDigest($row, $columns);
                    $count++;
                }
                $actual = str_repeat("\0", 32);
                $actualCount = 0;
                foreach ($target->query('SELECT ' . $select . ' FROM ' . $table) as $row) {
                    $actual = $actual ^ mysqlMigrationDigest($row, $columns);
                    $actualCount++;
                }
                if ($actualCount !== $count || !hash_equals($digest, $actual)) {
                    throw new RuntimeException('Verificação de cópia falhou em ' . $table . '.');
                }
                $counts[$table] = $count;
            }
            $target->commit();
        } catch (Throwable $e) {
            if ($target->inTransaction()) $target->rollBack();
            throw $e;
        }
        foreach ($schema['tables'] as $table => $definition) foreach ($definition['foreign'] as $fk) {
            $child = mysqlIdentifier($target->prefix() . $table);
            $parent = mysqlIdentifier($target->prefix() . $fk['table']);
            $column = mysqlIdentifier($fk['column']);
            $key = mysqlIdentifier($fk['target']);
            $scope = $target->scope() === 'platform' ? '' : ' AND c.tenant_id=' . $target->quote(substr($target->scope(), 7));
            $join = $target->scope() === 'platform' ? '' : ' AND c.tenant_id=p.tenant_id';
            $n = $target->nativeQuery("SELECT COUNT(*) FROM $child c LEFT JOIN $parent p ON c.$column=p.$key $join
                WHERE c.$column IS NOT NULL AND p.$key IS NULL $scope")->fetchColumn();
            if ((int) $n !== 0) throw new RuntimeException('Referência inválida em ' . $table . '.');
        }
    } finally { $target->nativeExec('SET FOREIGN_KEY_CHECKS=1'); }
    return $counts;
}

function migrateMulticashToMysql(bool $activate = false): array
{
    if (PHP_SAPI !== 'cli') {
        if (function_exists('set_time_limit')) @set_time_limit(0);
        ignore_user_abort(true);
    }
    $config = mysqlConfig();
    $target = new MulticashMysql('platform', $config);
    // Never overwrite an existing Multicash schema or another application's tables.
    foreach ($target->nativeQuery('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
        if (str_starts_with(strtolower($table), 'cp_')) {
            throw new RuntimeException('O destino já contém tabelas Multicash. Migração interrompida.');
        }
    }
    $flag = multicashEnv('MAINTENANCE_PATH') ?: dirname(__DIR__) . '/storage/maintenance.flag';
    $handle = @fopen($flag, 'x');
    if (!$handle) throw new RuntimeException('Não foi possível iniciar a manutenção.');
    $flagToken = bin2hex(random_bytes(16));
    if (fwrite($handle, $flagToken) !== strlen($flagToken)) {
        fclose($handle); @unlink($flag);
        throw new RuntimeException('Não foi possível registrar a manutenção.');
    }
    fclose($handle);
    $clearFlag = static function () use ($flag, $flagToken): void {
        if (is_file($flag) && hash_equals($flagToken, (string) @file_get_contents($flag))) @unlink($flag);
    };
    register_shutdown_function($clearFlag);
    $locked = []; $created = []; $oldDriver = getenv('MULTICASH_DB_DRIVER');
    $migrationLock = false;
    try {
        // Block web requests and workers, then lock each SQLite source for a consistent copy.
        putenv('MULTICASH_DB_DRIVER=sqlite');
        $platform = platformDatabase();
        $sources = ['platform'=>$platform];
        foreach (queryRows($platform, 'SELECT * FROM tenants') as $tenant) {
            $path = tenantDatabasePath($tenant);
            if (!is_file($path)) throw new RuntimeException('Banco SQLite de empresa ausente.');
            $sources['tenant:' . mysqlTenantId($tenant['id'])] = connectDatabase($path);
        }
        foreach ($sources as $source) { $source->exec('BEGIN IMMEDIATE'); $locked[] = $source; }
        $lock = $target->prepare('SELECT GET_LOCK(?, 0)');
        $lockName = 'cashplus:migrate:' . substr(hash('sha256', (string) ($config['database'] ?? '')), 0, 40);
        $lock->execute([$lockName]);
        if ((int) $lock->fetchColumn() !== 1) throw new RuntimeException('Outra migração está em andamento.');
        $migrationLock = true;
        // Recheck after obtaining the lock.
        foreach ($target->nativeQuery('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
            if (str_starts_with(strtolower($table), 'cp_')) throw new RuntimeException('Destino deixou de estar vazio.');
        }
        $schemas = require __DIR__ . '/mysql-schema.php';
        $counts = [];
        foreach ($sources as $scope => $source) {
            $destination = new MulticashMysql($scope, $config);
            $created[] = $scope;
            $counts[$scope] = mysqlCopyScope($source, $destination, $schemas[$scope === 'platform' ? 'platform' : 'tenant']);
        }
        if ($activate) {
            $config['enabled'] = true;
            mysqlWriteConfig($config);
        }
        return $counts;
    } catch (Throwable $e) {
        foreach (array_reverse($created) as $scope) {
            try { mysqlRemoveNewScope($scope); } catch (Throwable $cleanup) {
                error_log('Multicash: limpeza de migração incompleta falhou.');
            }
        }
        if ($created) {
            try {
                $remaining = $target->nativeQuery('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
                // The destination was empty before this migration acquired its lock.
                // Remove only the shared tables created by this interrupted import.
                if ($migrationLock) {
                    $target->nativeExec('SET FOREIGN_KEY_CHECKS=0');
                    try {
                        foreach (array_keys((require __DIR__ . '/mysql-schema.php')['tenant']['tables']) as $name) {
                            $target->nativeExec('DROP TABLE IF EXISTS ' . mysqlIdentifier('cp_s_' . $name));
                        }
                        if (in_array('cp_schema_versions', $remaining, true)) {
                            $target->nativeExec("DELETE FROM cp_schema_versions WHERE scope IN ('shared_schema','shared_data')");
                        }
                    } finally { $target->nativeExec('SET FOREIGN_KEY_CHECKS=1'); }
                    $remaining = $target->nativeQuery('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
                }
                if (in_array('cp_schema_versions', $remaining, true) &&
                    (int) $target->nativeQuery('SELECT COUNT(*) FROM cp_schema_versions')->fetchColumn() === 0 &&
                    count(array_filter($remaining, static fn($t) => str_starts_with(strtolower($t), 'cp_'))) === 1) {
                    $target->nativeExec('DROP TABLE cp_schema_versions');
                }
            } catch (Throwable $cleanup) { error_log('Multicash: limpeza de versão incompleta falhou.'); }
        }
        throw $e;
    } finally {
        foreach (array_reverse($locked) as $source) { try { $source->exec('ROLLBACK'); } catch (Throwable $e) {} }
        if ($migrationLock) {
            try { $q = $target->prepare('SELECT RELEASE_LOCK(?)'); $q->execute([$lockName]); } catch (Throwable $e) {}
        }
        if ($oldDriver === false) putenv('MULTICASH_DB_DRIVER'); else putenv('MULTICASH_DB_DRIVER=' . $oldDriver);
        $clearFlag();
    }
}

// Keep existing command integrations working.
function migrateCashplusToMysql(bool $activate = false): array
{
    return migrateMulticashToMysql($activate);
}
