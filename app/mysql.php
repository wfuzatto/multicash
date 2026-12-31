<?php
declare(strict_types=1);

require_once __DIR__ . '/mysql-pinned.php';
require_once __DIR__ . '/mysql-shared.php';
require_once __DIR__ . '/environment.php';

// Configuration is kept outside version control. An invalid MySQL configuration
// must fail closed so the application never silently writes to a different DB.
function mysqlConfigPath(): string
{
    return multicashEnv('MYSQL_CONFIG') ?: dirname(__DIR__) . '/storage/mysql-config.php';
}

function mysqlConfig(): array
{
    $path = mysqlConfigPath();
    $config = is_file($path) ? require $path : [];
    if (!is_array($config)) throw new RuntimeException('Configuração MySQL inválida.');
    foreach (['host','port','database','user','password','tls','ca','pin'] as $key) {
        $value = multicashEnv('MYSQL_' . strtoupper($key));
        if ($value !== false) $config[$key] = $value;
    }
    return $config;
}

function mysqlConfigured(): bool
{
    $driver = multicashEnv('DB_DRIVER');
    if ($driver !== false && $driver !== '') {
        if (!in_array($driver, ['mysql','sqlite'], true)) throw new RuntimeException('Driver inválido.');
        return $driver === 'mysql';
    }
    return !empty(mysqlConfig()['enabled']);
}

function mysqlTenantId(string $id): string
{
    if ($id !== 'legacy' && !preg_match('/^[a-f0-9]{32}$/D', $id)) {
        throw new RuntimeException('Empresa inválida.');
    }
    return $id;
}

function mysqlSystemCa(): ?string
{
    $locations = function_exists('openssl_get_cert_locations') ? openssl_get_cert_locations() : [];
    foreach ([ini_get('openssl.cafile'), ini_get('curl.cainfo'), $locations['ini_cafile'] ?? '',
        $locations['default_cert_file'] ?? '', '/etc/ssl/certs/ca-certificates.crt',
        '/etc/pki/tls/certs/ca-bundle.crt', '/etc/ssl/cert.pem',
        'C:/xampp/apache/bin/curl-ca-bundle.crt', 'C:/xampp/php/extras/ssl/cacert.pem'] as $path) {
        if (is_string($path) && $path !== '' && is_file($path) && is_readable($path)) return $path;
    }
    return null;
}

final class MulticashMysql extends PDO
{
    private array $tables;
    private string $lockName;
    private ?MulticashPinnedMysql $wire = null;

    public function __construct(private string $scope, array $config, private bool $legacy = false)
    {
        $host = (string) ($config['host'] ?? '');
        $name = (string) ($config['database'] ?? '');
        $user = (string) ($config['user'] ?? '');
        $port = (int) ($config['port'] ?? 3306);
        if (!preg_match('/^[a-zA-Z0-9.:-]+$/D', $host) || !preg_match('/^[a-zA-Z0-9_]+$/D', $name) ||
            $user === '' || !array_key_exists('password', $config) || $port < 1 || $port > 65535) {
            throw new RuntimeException('Configuração MySQL incompleta.');
        }
        if ($scope === 'platform') $this->prefix = 'cp_p_';
        elseif (str_starts_with($scope, 'tenant:')) {
            $id = mysqlTenantId(substr($scope, 7));
            $this->prefix = $legacy ? 'cp_t_' . $id . '_' : 'cp_s_';
        }
        else throw new RuntimeException('Escopo MySQL inválido.');
        $schema = require __DIR__ . '/mysql-schema.php';
        $this->tables = $schema[$scope === 'platform' ? 'platform' : 'tenant']['tables'];
        $this->lockName = 'cashplus:' . substr(hash('sha256', $name . ':' .
            ($scope === 'platform' ? 'cp_p_' : 'cp_t_' . substr($scope, 7) . '_')), 0, 48);
        $tls = filter_var($config['tls'] ?? !in_array(strtolower($host), ['localhost','127.0.0.1','::1'], true), FILTER_VALIDATE_BOOLEAN);
        if (!empty($config['pin'])) {
            if (!$tls) throw new RuntimeException('TLS é obrigatório com impressão digital.');
            $this->wire = new MulticashPinnedMysql($config);
            $this->nativeExec("SET time_zone = '+00:00'");
            $mode = (string) $this->nativeQuery('SELECT @@SESSION.sql_mode')->fetchColumn();
            $mode = implode(',', array_filter(explode(',', $mode), static fn($v) => $v !== 'ONLY_FULL_GROUP_BY'));
            $this->nativeExec('SET SESSION sql_mode=' . $this->quote($mode));
            return;
        }
        $options = [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES=>false, PDO::ATTR_TIMEOUT=>8, PDO::MYSQL_ATTR_FOUND_ROWS=>true];
        if ($tls) {
            $options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = true;
            $ca = (string) ($config['ca'] ?? '') ?: mysqlSystemCa();
            if (!$ca || !is_file($ca) || !is_readable($ca)) throw new RuntimeException('Certificado CA do MySQL indisponível.');
            $options[PDO::MYSQL_ATTR_SSL_CA] = $ca;
        } elseif (!in_array(strtolower($host), ['localhost','127.0.0.1','::1'], true)) {
            throw new RuntimeException('TLS é obrigatório para MySQL remoto.');
        }
        parent::__construct("mysql:host=$host;port=$port;dbname=$name;charset=utf8mb4", $user, (string) $config['password'], $options);
        if ($tls) {
            $cipher = parent::query("SHOW SESSION STATUS LIKE 'Ssl_cipher'")->fetch(PDO::FETCH_NUM);
            if (empty($cipher[1])) throw new RuntimeException('Conexão MySQL sem TLS.');
        }
        parent::exec("SET time_zone = '+00:00'");
        // Some MariaDB versions do not infer functional dependency in GROUP BY.
        $mode = (string) parent::query('SELECT @@SESSION.sql_mode')->fetchColumn();
        $mode = implode(',', array_filter(explode(',', $mode), static fn($v) => $v !== 'ONLY_FULL_GROUP_BY'));
        parent::exec('SET SESSION sql_mode=' . parent::quote($mode));
    }

    private string $prefix;
    public function prefix(): string { return $this->prefix; }
    public function scope(): string { return $this->scope; }
    public function legacy(): bool { return $this->legacy; }
    public function nativeExec(string $sql): int|false
    {
        if (!$this->wire) return parent::exec($sql);
        [, , $affected] = $this->wire->query($sql); return $affected;
    }
    public function nativeQuery(string $sql): PDOStatement|false
    {
        if (!$this->wire) return parent::query($sql);
        $stmt = new MulticashPinnedStatement($this->wire, $sql); $stmt->execute(); return $stmt;
    }
    public function nativePrepare(string $sql): PDOStatement|false
    {
        return $this->wire ? new MulticashPinnedStatement($this->wire, $sql) : parent::prepare($sql);
    }
    public function beginTransaction(): bool { return $this->wire ? $this->wire->transaction('START TRANSACTION') : parent::beginTransaction(); }
    public function commit(): bool { return $this->wire ? $this->wire->transaction('COMMIT') : parent::commit(); }
    public function rollBack(): bool { return $this->wire ? $this->wire->transaction('ROLLBACK') : parent::rollBack(); }
    public function inTransaction(): bool { return $this->wire ? $this->wire->inTransaction() : parent::inTransaction(); }
    public function lastInsertId(?string $name = null): string|false { return $this->wire ? $this->wire->insertId() : parent::lastInsertId($name); }
    public function quote(string $string, int $type = PDO::PARAM_STR): string|false
    {
        return $this->wire ? $this->wire->quote($string) : parent::quote($string, $type);
    }

    public function acquire(): void
    {
        $q = $this->wire ? new MulticashPinnedStatement($this->wire, 'SELECT GET_LOCK(?, 15)') : parent::prepare('SELECT GET_LOCK(?, 15)');
        $q->execute([$this->lockName]);
        if ((int) $q->fetchColumn() !== 1) throw new RuntimeException('Banco ocupado. Tente novamente.');
    }
    public function release(): void
    {
        $q = $this->wire ? new MulticashPinnedStatement($this->wire, 'SELECT RELEASE_LOCK(?)') : parent::prepare('SELECT RELEASE_LOCK(?)');
        $q->execute([$this->lockName]);
    }

    private function translate(string $sql): string
    {
        $shared = $this->scope !== 'platform' && !$this->legacy;
        if ($shared) $sql = mysqlSharedSql($sql, substr($this->scope, 7), $this->tables);
        $sql = str_replace(['INSERT OR IGNORE INTO','INSERT OR REPLACE INTO',
            "datetime('now','-1 day')", "date(l.created_at,'-3 hours')", 'AS TEXT)',
            'ON CONFLICT(source,external_id) DO UPDATE SET'],
            ['INSERT IGNORE INTO','REPLACE INTO','(UTC_TIMESTAMP() - INTERVAL 1 DAY)',
             'DATE(DATE_SUB(l.created_at, INTERVAL 3 HOUR))','AS CHAR)', 'ON DUPLICATE KEY UPDATE'], $sql);
        $sql = preg_replace('/\bexcluded\.([a-z_]+)\b/i', 'VALUES($1)', $sql);
        // Tokenize SQL so that table names in literals and values are never rewritten.
        $pattern = <<<'REGEX'
~'(?:''|\\\\.|[^'])*'|"(?:""|\\\\.|[^"])*"|`(?:``|[^`])*`|[A-Za-z_][A-Za-z0-9_]*|\s+|.~s
REGEX;
        $expect = false;
        $previous = '';
        $reserved = ['event','comment','since','original','condition','rank','groups','read','write','window','rows'];
        return preg_replace_callback($pattern, function (array $m) use (&$expect, &$previous, $reserved, $shared): string {
            $token = $m[0];
            if (ctype_space($token)) return $token;
            $word = strtolower($token);
            if ($expect) {
                $expect = false;
                if (!$shared && isset($this->tables[$word])) {
                    $previous = $word;
                    return '`' . $this->prefix . $word . '`';
                }
            }
            if (in_array($word, ['from','join','into'], true) || ($word === 'update' && $previous !== 'key')) $expect = true;
            $previous = $word;
            return in_array($word, $reserved, true) ? '`' . $token . '`' : $token;
        }, $sql) ?? throw new RuntimeException('SQL inválido.');
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $sql = $this->translate($query);
        return $this->wire ? new MulticashPinnedStatement($this->wire, $sql) : parent::prepare($sql, $options);
    }
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $sql = $this->translate($query);
        if ($this->wire) {
            $stmt = new MulticashPinnedStatement($this->wire, $sql, $fetchMode ?? PDO::FETCH_ASSOC, $fetchModeArgs);
            $stmt->execute(); return $stmt;
        }
        return $fetchMode === null ? parent::query($sql) : parent::query($sql, $fetchMode, ...$fetchModeArgs);
    }
    public function exec(string $statement): int|false { return $this->nativeExec($this->translate($statement)); }
}

function mysqlOpen(string $scope): MulticashMysql
{
    if (!in_array('mysql', PDO::getAvailableDrivers(), true)) throw new RuntimeException('Habilite pdo_mysql no PHP.');
    return new MulticashMysql($scope, mysqlConfig());
}

function mysqlIdentifier(string $name): string
{
    if (!preg_match('/^[a-zA-Z0-9_]+$/D', $name) || strlen($name) > 64) throw new RuntimeException('Identificador inválido.');
    return '`' . $name . '`';
}

function mysqlSchemaReady(MulticashMysql $db): bool
{
    $exists = $db->nativeQuery("SELECT COUNT(*) FROM information_schema.TABLES
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='cp_schema_versions'")->fetchColumn();
    if (!$exists) return false;
    $shared = $db->scope() !== 'platform' && !$db->legacy();
    $q = $db->nativeQuery('SELECT version FROM cp_schema_versions WHERE scope=' .
        $db->quote($shared ? 'shared_schema' : $db->scope()));
    return (int) $q->fetchColumn() === ($shared ? 3 : ($db->scope() === 'platform' ? 4 : 2));
}

function mysqlEnsurePublicIds(MulticashMysql $db): void
{
    $db->nativeExec('CREATE TABLE IF NOT EXISTS cp_p_platform_public_ids (
        public_id VARCHAR(255) NOT NULL PRIMARY KEY,
        tenant_id VARCHAR(255) NOT NULL,
        resource VARCHAR(255) NOT NULL,
        record_id BIGINT NOT NULL,
        UNIQUE KEY uq_public_record (tenant_id,resource,record_id),
        CONSTRAINT cp_fk_public_ids_tenant FOREIGN KEY (tenant_id) REFERENCES cp_p_tenants(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
}

function mysqlEnsureIntegrationTokenCiphertext(MulticashMysql $db): void
{
    $table = $db->prefix() . 'platform_integration_tokens';
    $q = $db->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?');
    $q->execute([$table, 'token_ciphertext']);
    if (!(int) $q->fetchColumn()) {
        $db->nativeExec('ALTER TABLE ' . mysqlIdentifier($table) . ' ADD COLUMN token_ciphertext LONGTEXT NULL');
    }
}

function mysqlRemoveNewTenant(string $id): void
{
    mysqlRemoveNewScope('tenant:' . mysqlTenantId($id));
}

// Only for scopes created by an interrupted provisioning or migration.
function mysqlRemoveNewScope(string $scope): void
{
    $db = mysqlOpen($scope);
    if ($scope !== 'platform') {
        // Shared tables belong to every hotel. Remove only the unfinished hotel.
        if (!mysqlSchemaReady($db)) return;
        $db->nativeExec('SET FOREIGN_KEY_CHECKS=0');
        try {
            $schema = (require __DIR__ . '/mysql-schema.php')['tenant']['tables'];
            foreach (array_keys($schema) as $table) $db->exec('DELETE FROM ' . $table);
        } finally { $db->nativeExec('SET FOREIGN_KEY_CHECKS=1'); }
        return;
    }
    $db->acquire();
    try {
        $schema = (require __DIR__ . '/mysql-schema.php')[$scope === 'platform' ? 'platform' : 'tenant']['tables'];
        $db->nativeExec('SET FOREIGN_KEY_CHECKS=0');
        try {
            foreach (array_keys($schema) as $table) {
                $db->nativeExec('DROP TABLE IF EXISTS ' . mysqlIdentifier($db->prefix() . $table));
            }
        } finally { $db->nativeExec('SET FOREIGN_KEY_CHECKS=1'); }
        $q = $db->prepare('DELETE FROM cp_schema_versions WHERE scope=?');
        $q->execute([$db->scope()]);
    } finally { $db->release(); }
}

function mysqlWriteConfig(array $config): void
{
    $path = mysqlConfigPath();
    $dir = dirname($path);
    if (!is_dir($dir) || !is_writable($dir)) throw new RuntimeException('Diretório de configuração indisponível.');
    $tmp = tempnam($dir, 'mysql-config-');
    if ($tmp === false) throw new RuntimeException('Não foi possível criar a configuração.');
    try {
        @chmod($tmp, 0600);
        $content = "<?php\nreturn " . var_export($config, true) . ";\n";
        if (file_put_contents($tmp, $content, LOCK_EX) === false || !rename($tmp, $path)) {
            throw new RuntimeException('Não foi possível salvar a configuração.');
        }
        @chmod($path, 0600);
        if (function_exists('opcache_invalidate')) @opcache_invalidate($path, true);
    } finally { if (is_file($tmp)) @unlink($tmp); }
}

function mysqlInstallSchema(MulticashMysql $db): void
{
    if ($db->scope() !== 'platform' && !$db->legacy()) {
        mysqlInstallSharedSchema($db);
        return;
    }
    if (mysqlSchemaReady($db)) return;
    $db->acquire();
    try {
        if (mysqlSchemaReady($db)) return;
        $db->nativeExec('CREATE TABLE IF NOT EXISTS cp_schema_versions (scope VARCHAR(48) PRIMARY KEY, version INT NOT NULL)
            ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
        $version = $db->prepare('SELECT version FROM cp_schema_versions WHERE scope=?');
        $version->execute([$db->scope()]);
        $currentVersion = (int) $version->fetchColumn();
        if ($db->scope() === 'platform' && $currentVersion === 2) {
            mysqlEnsureIntegrationTokenCiphertext($db);
            $db->prepare('UPDATE cp_schema_versions SET version=3 WHERE scope=?')->execute([$db->scope()]);
            $currentVersion = 3;
        }
        if ($db->scope() === 'platform' && $currentVersion === 3) {
            mysqlEnsurePublicIds($db);
            $db->prepare('UPDATE cp_schema_versions SET version=4 WHERE scope=?')->execute([$db->scope()]);
            return;
        }
        if ($db->scope() !== 'platform' && $currentVersion === 1) {
            $columns = [
                'customers' => ['sex' => 'VARCHAR(255) NULL'],
                'settings' => [
                    'survey_intro' => "VARCHAR(255) NOT NULL DEFAULT 'Conte como foi sua estadia.'",
                    'survey_question' => "VARCHAR(255) NOT NULL DEFAULT 'Qual a chance de recomendar o hotel?'",
                    'survey_comment_label' => "VARCHAR(255) NOT NULL DEFAULT 'Comentário opcional'",
                    'wa_app_id' => "VARCHAR(255) NOT NULL DEFAULT ''",
                    'wa_config_id' => "VARCHAR(255) NOT NULL DEFAULT ''",
                    'wa_app_secret' => "VARCHAR(2048) NOT NULL DEFAULT ''",
                ],
            ];
            foreach ($columns as $table => $definitions) foreach ($definitions as $column => $definition) {
                $name = $db->prefix() . $table;
                $q = $db->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS
                    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?');
                $q->execute([$name, $column]);
                if (!(int) $q->fetchColumn()) {
                    $db->nativeExec('ALTER TABLE ' . mysqlIdentifier($name) . ' ADD COLUMN ' .
                        mysqlIdentifier($column) . ' ' . $definition);
                }
            }
            $q = $db->prepare('UPDATE notification_templates SET body=? WHERE event=? AND body=?');
            $q->execute(['Olá, {nome}. Você recebeu {valor} de cashback. Saldo disponível {saldo}. Consulte {portal}',
                'credit', 'Olá, {nome}. Sua estadia gerou {valor} de cashback. Saldo disponível {saldo}. Consulte {portal}']);
            $db->prepare('UPDATE cp_schema_versions SET version=2 WHERE scope=?')->execute([$db->scope()]);
            return;
        }
        $schemas = require __DIR__ . '/mysql-schema.php';
        $schema = $schemas[$db->scope() === 'platform' ? 'platform' : 'tenant'];
        $prefix = $db->prefix();
        foreach ($schema['tables'] as $name => $table) {
            $indexed = [];
            foreach ($table['indexes'] as $index) foreach ($index['columns'] as $c) $indexed[$c] = true;
            foreach ($table['foreign'] as $fk) $indexed[$fk['column']] = true;
            $parts = []; $primary = [];
            foreach ($table['columns'] as $column) {
                $c = $column['name']; $isInt = strtoupper($column['type']) === 'INTEGER';
                $pk = (int) $column['pk'];
                if ($pk) $primary[$pk] = mysqlIdentifier($c);
                $large = in_array($c, ['body','message','payload','details','description','comment','features','smtp_secret','wa_secret'], true);
                $secret = in_array($c, ['smtp_secret','wa_secret'], true);
                $type = $isInt ? 'BIGINT' : (($large && !isset($indexed[$c]) && !$pk) ?
                    (($column['dflt_value'] !== null && !$secret) ? 'VARCHAR(2048)' : 'LONGTEXT') :
                    ('VARCHAR(' . ($c === 'wa_app_secret' ? 2048 : ($c === 'public_url' ? 1024 : ($c === 'template_name' ? 512 : 255))) . ')'));
                $ci = in_array($name . '.' . $c, ['users.email','platform_users.email','categories.name','tenants.slug','platform_accounts.email'], true);
                $part = mysqlIdentifier($c) . ' ' . $type . ($ci ? ' COLLATE utf8mb4_unicode_ci' : '');
                $part .= ($column['notnull'] || $pk) ? ' NOT NULL' : ' NULL';
                if ($pk && $isInt && $table['auto']) $part .= ' AUTO_INCREMENT';
                if ($column['dflt_value'] !== null && !$secret) $part .= ' DEFAULT ' . $column['dflt_value'];
                $parts[] = $part;
            }
            if ($primary) { ksort($primary); $parts[] = 'PRIMARY KEY (' . implode(',', $primary) . ')'; }
            foreach ($table['indexes'] as $i => $index) {
                if ($index['partial']) {
                    if ($name !== 'point_ledger') throw new RuntimeException('Índice parcial desconhecido.');
                    $parts[] = "earn_stay_id BIGINT GENERATED ALWAYS AS (CASE WHEN kind='earn' THEN stay_id ELSE NULL END) STORED";
                    $parts[] = 'UNIQUE KEY ix_' . $i . ' (earn_stay_id)';
                } else {
                    $cols = implode(',', array_map('mysqlIdentifier', $index['columns']));
                    $parts[] = ($index['unique'] ? 'UNIQUE ' : '') . 'KEY ix_' . $i . ' (' . $cols . ')';
                }
            }
            foreach ($table['checks'] as $i => $check) {
                $constraint = 'cp_ck_' . substr(hash('sha256', $prefix . $name . ':' . $i), 0, 20);
                $parts[] = 'CONSTRAINT ' . mysqlIdentifier($constraint) . ' CHECK (' . $check . ')';
            }
            $db->nativeExec('CREATE TABLE IF NOT EXISTS ' . mysqlIdentifier($prefix . $name) . ' (' .
                implode(',', $parts) . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
        }
        foreach ($schema['tables'] as $name => $table) foreach ($table['foreign'] as $fk) {
            $constraint = 'cp_fk_' . substr(hash('sha256', $prefix . $name . ':' . $fk['column']), 0, 24);
            $q = $db->prepare('SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS
                WHERE CONSTRAINT_SCHEMA=DATABASE() AND CONSTRAINT_NAME=?');
            $q->execute([$constraint]);
            if ((int) $q->fetchColumn()) continue;
            $db->nativeExec('ALTER TABLE ' . mysqlIdentifier($prefix . $name) . ' ADD CONSTRAINT ' . mysqlIdentifier($constraint) .
                ' FOREIGN KEY (' . mysqlIdentifier($fk['column']) . ') REFERENCES ' .
                mysqlIdentifier($prefix . $fk['table']) . ' (' . mysqlIdentifier($fk['target']) . ')');
        }
        foreach ($schema['seeds'] as $table => $rows) foreach ($rows as $row) {
            $cols = array_keys($row);
            $sql = 'INSERT IGNORE INTO ' . mysqlIdentifier($prefix . $table) . ' (' .
                implode(',', array_map('mysqlIdentifier', $cols)) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')';
            $db->prepare($sql)->execute(array_values($row));
        }
        if ($db->scope() === 'platform') mysqlEnsureIntegrationTokenCiphertext($db);
        $db->prepare('INSERT INTO cp_schema_versions(scope,version) VALUES (?,?)
            ON DUPLICATE KEY UPDATE version=VALUES(version)')->execute([$db->scope(), $db->scope() === 'platform' ? 4 : 2]);
    } finally { $db->release(); }
}

// Compatibility for code loaded during a rolling deployment.
class_alias(MulticashMysql::class, 'CashplusMysql');
