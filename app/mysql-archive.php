<?php
declare(strict_types=1);

// The backup contains the frozen legacy tables, encrypted and authenticated.
// A complete, verified backup is required before any archive table is dropped.
function mysqlArchiveKey(): string
{
    require_once __DIR__ . '/notifications.php';
    return loadSecretKey(null, true);
}

function mysqlArchiveTables(MulticashMysql $db): array
{
    $schema = (require __DIR__ . '/mysql-schema.php')['tenant']['tables'];
    $tables = [];
    foreach ($db->nativeQuery('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $name) {
        if (!preg_match('/^cp_a_(legacy|[a-f0-9]{32})_([a-z_]+)$/D', $name, $m)) continue;
        if (!isset($schema[$m[2]])) throw new RuntimeException('Arquivo de hotel desconhecido.');
        $tables[$name] = $schema[$m[2]];
    }
    ksort($tables);
    return $tables;
}

function mysqlArchiveWrite($file, string $bytes): void
{
    for ($offset = 0, $length = strlen($bytes); $offset < $length;) {
        $n = fwrite($file, substr($bytes, $offset));
        if ($n === false || $n === 0) throw new RuntimeException('Falha ao gravar o backup.');
        $offset += $n;
    }
}

function mysqlArchiveReadBytes($file, int $length): string
{
    $bytes = '';
    while (strlen($bytes) < $length && !feof($file)) {
        $part = fread($file, $length - strlen($bytes));
        if ($part === false || $part === '') break;
        $bytes .= $part;
    }
    if (strlen($bytes) !== $length) throw new RuntimeException('Backup incompleto.');
    return $bytes;
}

function mysqlArchiveRead(string $path, string $key, ?callable $visit = null): array
{
    $file = fopen($path, 'rb');
    if (!$file) throw new RuntimeException('Backup indisponível.');
    $result = []; $current = null; $finished = false;
    try {
        if (mysqlArchiveReadBytes($file, 8) !== "CPARCH1\n") throw new RuntimeException('Backup inválido.');
        $header = mysqlArchiveReadBytes($file, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);
        $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($header, $key);
        while (!feof($file)) {
            $size = unpack('N', mysqlArchiveReadBytes($file, 4))[1];
            if ($size < SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES || $size > 67108864) {
                throw new RuntimeException('Registro de backup inválido.');
            }
            $plain = sodium_crypto_secretstream_xchacha20poly1305_pull($state, mysqlArchiveReadBytes($file, $size));
            if ($plain === false) throw new RuntimeException('Falha na autenticação do backup.');
            [$body, $tag] = $plain;
            $record = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
            $type = $record['type'] ?? '';
            if ($type === 'table') {
                $name = $record['name'] ?? '';
                if ($current !== null || isset($result[$name]) ||
                    !preg_match('/^cp_a_(?:legacy|[a-f0-9]{32})_[a-z_]+$/D', $name)) {
                    throw new RuntimeException('Tabela inválida no backup.');
                }
                $current = $name; $hash = hash_init('sha256'); $count = 0;
            } elseif ($type === 'row') {
                if ($current === null || !is_array($record['values'] ?? null)) throw new RuntimeException('Linha inválida.');
                hash_update($hash, json_encode($record['values'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
                $count++;
            } elseif ($type === 'endtable') {
                if ($current === null) throw new RuntimeException('Fim de tabela inválido.');
                $result[$current] = [$count, hash_final($hash)];
                $current = null;
            } elseif ($type === 'end') {
                if ($current !== null || $tag !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL ||
                    fread($file, 1) !== '') throw new RuntimeException('Fim de backup inválido.');
                $finished = true;
            } else throw new RuntimeException('Registro de backup desconhecido.');
            if ($visit) $visit($record);
            if ($finished) break;
            if ($tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL) throw new RuntimeException('Backup incompleto.');
        }
        if (!$finished) throw new RuntimeException('Backup incompleto.');
        return $result;
    } finally { fclose($file); }
}

function mysqlArchiveBackup(MulticashMysql $db, array $tables, string $directory, string $key): string
{
    if (!$tables || !is_dir($directory)) throw new RuntimeException('Diretório de backup indisponível.');
    $path = rtrim($directory, '/\\') . '/multicash-archive-' . bin2hex(random_bytes(20)) . '.cpa';
    $file = fopen($path, 'xb');
    if (!$file) throw new RuntimeException('Não foi possível criar o backup.');
    @chmod($path, 0600);
    $expected = [];
    try {
        [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
        mysqlArchiveWrite($file, "CPARCH1\n" . $header);
        $write = static function (array $record, bool $final = false) use ($file, &$state): void {
            $data = json_encode($record, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $tag = $final ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE;
            $cipher = sodium_crypto_secretstream_xchacha20poly1305_push($state, $data, '', $tag);
            if (strlen($cipher) > 67108864) throw new RuntimeException('Registro de backup grande demais.');
            mysqlArchiveWrite($file, pack('N', strlen($cipher)) . $cipher);
        };
        foreach ($tables as $name => $definition) {
            $identifier = mysqlIdentifier($name);
            $ddl = $db->nativeQuery('SHOW CREATE TABLE ' . $identifier)->fetch(PDO::FETCH_NUM)[1];
            $write(['type'=>'table','name'=>$name,'ddl'=>$ddl]);
            $cols = array_column($definition['columns'], 'name');
            $pk = array_values(array_filter($definition['columns'], static fn($c) => $c['pk']));
            usort($pk, static fn($a,$b) => $a['pk'] <=> $b['pk']);
            $select = implode(',', array_map('mysqlIdentifier', $cols));
            $order = implode(',', array_map(static fn($c) => mysqlIdentifier($c['name']), $pk));
            if ($order === '') throw new RuntimeException('Tabela sem chave primária.');
            $rows = $db->nativeQuery("SELECT $select FROM $identifier ORDER BY $order");
            $hash = hash_init('sha256'); $count = 0;
            while ($row = $rows->fetch(PDO::FETCH_ASSOC)) {
                $values = [];
                foreach ($definition['columns'] as $c) {
                    $v = $row[$c['name']];
                    $values[] = $v === null ? null : (strtoupper($c['type']) === 'INTEGER' ? (int) $v : (string) $v);
                }
                hash_update($hash, json_encode($values, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
                $count++;
                $write(['type'=>'row','values'=>$values]);
            }
            $expected[$name] = [$count, hash_final($hash)];
            $write(['type'=>'endtable']);
        }
        $write(['type'=>'end'], true);
        if (!fflush($file)) throw new RuntimeException('Falha ao finalizar o backup.');
    } finally { fclose($file); }
    if (mysqlArchiveRead($path, $key) !== $expected) throw new RuntimeException('Verificação do backup falhou.');
    foreach ($tables as $name => $definition) {
        if (mysqlSharedDigest($db, $name, $definition, null) !== $expected[$name]) {
            throw new RuntimeException('A origem mudou durante o backup.');
        }
    }
    return $path;
}

function mysqlArchiveRemove(MulticashMysql $db, string $directory, string $key): ?string
{
    if ($db->scope() !== 'platform') throw new RuntimeException('Operação restrita à plataforma.');
    $db->acquire();
    try {
        if ((int) $db->nativeQuery("SELECT version FROM cp_schema_versions WHERE scope='shared_data'")->fetchColumn() !== 1) {
            throw new RuntimeException('Migração compartilhada ainda não verificada.');
        }
        $tables = mysqlArchiveTables($db);
        if (!$tables) return null;
        $path = mysqlArchiveBackup($db, $tables, $directory, $key);
        $db->nativeExec('SET FOREIGN_KEY_CHECKS=0');
        try {
            $db->nativeExec('DROP TABLE ' . implode(',', array_map('mysqlIdentifier', array_keys($tables))));
        } finally { $db->nativeExec('SET FOREIGN_KEY_CHECKS=1'); }
        return $path;
    } finally { $db->release(); }
}

// Restore only the archived tables. Existing tables are never overwritten.
function mysqlArchiveRestore(MulticashMysql $db, string $path, string $key): void
{
    $records = mysqlArchiveRead($path, $key);
    if (!$records) throw new RuntimeException('Backup sem tabelas.');
    $existing = array_fill_keys($db->nativeQuery('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN), true);
    foreach ($records as $name => $_) if (isset($existing[$name])) throw new RuntimeException('Tabela de destino já existe.');
    $db->nativeExec('SET FOREIGN_KEY_CHECKS=0');
    try {
        $stmt = null;
        mysqlArchiveRead($path, $key, static function (array $record) use ($db, &$stmt): void {
            if ($record['type'] === 'table') {
                $name = $record['name']; $ddl = $record['ddl'] ?? '';
                if (!str_starts_with($ddl, 'CREATE TABLE ' . mysqlIdentifier($name) . ' (')) {
                    throw new RuntimeException('Definição de tabela inválida.');
                }
                $db->nativeExec($ddl);
                $parts = explode('_', $name, 4);
                $schema = (require __DIR__ . '/mysql-schema.php')['tenant']['tables'];
                $cols = array_column($schema[$parts[3]]['columns'] ?? [], 'name');
                if (!$cols) throw new RuntimeException('Tabela de backup desconhecida.');
                $stmt = $db->nativePrepare('INSERT INTO ' . mysqlIdentifier($name) . ' (' .
                    implode(',', array_map('mysqlIdentifier', $cols)) . ') VALUES (' .
                    implode(',', array_fill(0, count($cols), '?')) . ')');
            } elseif ($record['type'] === 'row') {
                $stmt->execute($record['values']);
            } elseif ($record['type'] === 'endtable') $stmt = null;
        });
    } finally { $db->nativeExec('SET FOREIGN_KEY_CHECKS=1'); }
}
