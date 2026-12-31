<?php
declare(strict_types=1);

// The application uses SQLite-compatible SQL. Scope every physical MySQL
// table reference here, including references inside subqueries and joins.
function mysqlSharedSql(string $sql, string $tenantId, array $tables): string
{
    mysqlTenantId($tenantId);
    $literal = "'" . $tenantId . "'";
    $pattern = <<<'REGEX'
~'(?:''|\\.|[^'])*'|"(?:""|\\.|[^"])*"|`(?:``|[^`])*`|[A-Za-z_][A-Za-z0-9_]*|\s+|.~s
REGEX;
    preg_match_all($pattern, $sql, $matches, PREG_OFFSET_CAPTURE);
    $tokens = [];
    $depth = 0;
    foreach ($matches[0] as [$value, $offset]) {
        if (ctype_space($value)) continue;
        if (strtolower(trim($value, '`')) === 'tenant_id' || $value === '#' ||
            ($value === ';' && trim(substr($sql, $offset + 1)) !== '') ||
            ($value === '/' && substr($sql, $offset, 2) === '/*') ||
            ($value === '-' && substr($sql, $offset, 2) === '--')) {
            throw new RuntimeException('Consulta de hotel contém um identificador ou comando reservado.');
        }
        if ($value === ')') $depth--;
        if ($depth < 0) throw new RuntimeException('SQL inválido.');
        $tokens[] = ['v'=>$value, 'w'=>strtolower(trim($value, "`")), 'p'=>$offset, 'd'=>$depth];
        if ($value === '(') $depth++;
    }
    if ($depth !== 0 || !$tokens) throw new RuntimeException('SQL inválido.');
    $word = static fn(int $i): string => $tokens[$i]['w'] ?? '';
    $edits = [];
    $replace = static function (int $i, string $value) use (&$edits, $tokens): void {
        $edits[] = [$tokens[$i]['p'], strlen($tokens[$i]['v']), $value];
    };
    $insert = static function (int $p, string $value) use (&$edits): void { $edits[] = [$p, 0, $value]; };
    $physical = static function (string $name) use ($tables): string {
        if (!isset($tables[$name])) throw new RuntimeException('Tabela fora do escopo do hotel: ' . $name);
        return '`cp_s_' . $name . '`';
    };
    $kind = $word(0);
    if (!in_array($kind, ['select','insert','update','delete'], true)) {
        throw new RuntimeException('Consulta de hotel não suportada.');
    }
    $target = -1;
    if ($kind === 'insert') {
        $i = 1;
        if ($word($i) === 'or' && in_array($word($i+1), ['ignore','replace'], true)) $i += 2;
        if ($word($i++) !== 'into') throw new RuntimeException('INSERT inválido.');
        $target = $i;
        $replace($target, $physical($word($target)));
        if ($word($target+1) !== '(') throw new RuntimeException('INSERT sem colunas.');
        $insert($tokens[$target+1]['p'] + 1, 'tenant_id,');
        $j = $target+2;
        while (isset($tokens[$j]) && !($word($j) === ')' && $tokens[$j]['d'] === 0)) $j++;
        if ($word($j+1) !== 'values' || $word($j+2) !== '(') throw new RuntimeException('INSERT sem VALUES.');
        $insert($tokens[$j+2]['p'] + 1, $literal . ',');
        // Multi-row VALUES is not used by the application. Reject it rather
        // than allowing a row without the tenant identifier.
        for ($k=$j+3; isset($tokens[$k]); $k++) {
            if ($tokens[$k]['d'] === 0 && $word($k) === ',') throw new RuntimeException('INSERT múltiplo não suportado.');
            if ($tokens[$k]['d'] === 0 && in_array($word($k), ['on','returning'], true)) break;
        }
    } elseif ($kind === 'update' || $kind === 'delete') {
        $target = $kind === 'update' ? 1 : 2;
        if ($kind === 'delete' && $word(1) !== 'from') throw new RuntimeException('DELETE inválido.');
        $replace($target, $physical($word($target)));
        $where = null;
        $end = strlen(rtrim($sql, " \t\r\n;"));
        for ($i=$target+1; isset($tokens[$i]); $i++) {
            if ($tokens[$i]['d'] !== 0) continue;
            if ($word($i) === 'where') { $where = $i; continue; }
            if (in_array($word($i), ['order','limit','returning'], true)) { $end = $tokens[$i]['p']; break; }
        }
        if ($where === null) $insert($end, ' WHERE tenant_id=' . $literal . ' ');
        else {
            $replace($where, 'WHERE tenant_id=' . $literal . ' AND (');
            $insert($end, ') ');
        }
    }
    $boundaries = ['where','join','left','right','inner','outer','cross','natural','on','using',
        'group','having','order','limit','offset','union','for','lock','window','use','force','ignore'];
    // FROM and JOIN may appear at any nesting depth. Explicit aliases are
    // retained, and unaliased tables keep their logical name as an alias.
    $fromAtDepth = [];
    foreach ($tokens as $i => $token) {
        $w = $token['w']; $d = $token['d'];
        if ($w === ')') unset($fromAtDepth[$d+1]);
        if ($w === 'select') unset($fromAtDepth[$d]);
        if (in_array($w, ['where','group','having','order','limit','union','for'], true)) unset($fromAtDepth[$d]);
        if ($w === ',' && isset($fromAtDepth[$d])) throw new RuntimeException('Junção por vírgula não suportada.');
        if ($w !== 'from' && $w !== 'join') continue;
        if ($kind === 'delete' && $i === 1) continue;
        $fromAtDepth[$d] = true;
        $j = $i+1;
        if ($word($j) === '(') continue;
        $name = $word($j);
        $table = $physical($name);
        $next = $word($j+1);
        $hasAlias = $next === 'as' || (preg_match('/^[a-z_][a-z0-9_]*$/D', $next) && !in_array($next, $boundaries, true));
        $replace($j, '(SELECT * FROM ' . $table . ' WHERE tenant_id=' . $literal . ')'
            . ($hasAlias ? '' : ' AS `' . $name . '`'));
    }
    usort($edits, static fn($a,$b) => $b[0] <=> $a[0] ?: $b[1] <=> $a[1]);
    foreach ($edits as [$offset,$length,$value]) $sql = substr_replace($sql, $value, $offset, $length);
    return $sql;
}

function mysqlInstallSharedSchema(CashplusMysql $db): void
{
    $ready = "SELECT version FROM cp_schema_versions WHERE scope='shared_schema'";
    if ((int) ($db->nativeQuery($ready)->fetchColumn() ?: 0) === 4) return;
    $lock = "CONCAT('cashplus:shared:',LEFT(SHA2(DATABASE(),256),40))";
    if ((int) $db->nativeQuery("SELECT GET_LOCK($lock,15)")->fetchColumn() !== 1) {
        throw new RuntimeException('Estrutura compartilhada ocupada.');
    }
    try {
        $version = (int) ($db->nativeQuery($ready)->fetchColumn() ?: 0);
        if ($version === 4) return;
        if ($version === 3) {
            mysqlEnsureStayPrograms($db);
            return;
        }
        if ($version === 2) {
            mysqlEnsureSurveyQuestions($db);
            return;
        }
        if ($version === 1) {
            $db->nativeExec("ALTER TABLE cp_s_settings ALTER COLUMN program_name SET DEFAULT 'Multicash Hotel'");
            $db->nativeExec("UPDATE cp_s_settings SET program_name='Multicash Hotel' WHERE program_name='Cashplus Hotel'");
            $db->nativeExec("UPDATE cp_schema_versions SET version=2 WHERE scope='shared_schema'");
            mysqlEnsureSurveyQuestions($db);
            return;
        }
        $schema = (require __DIR__ . '/mysql-schema.php')['tenant'];
        foreach ($schema['tables'] as $name => $table) {
            $indexed = [];
            foreach ($table['indexes'] as $index) foreach ($index['columns'] as $c) $indexed[$c] = true;
            foreach ($table['foreign'] as $fk) $indexed[$fk['column']] = true;
            $parts = ['tenant_id VARCHAR(32) COLLATE utf8mb4_bin NOT NULL'];
            $primary = [0=>'tenant_id'];
            foreach ($table['columns'] as $column) {
                $c = $column['name']; $isInt = strtoupper($column['type']) === 'INTEGER'; $pk = (int) $column['pk'];
                if ($pk) $primary[$pk] = mysqlIdentifier($c);
                $large = in_array($c, ['body','message','payload','details','description','comment','features','smtp_secret','wa_secret'], true);
                $secret = in_array($c, ['smtp_secret','wa_secret'], true);
                $type = $isInt ? 'BIGINT' : (($large && !isset($indexed[$c]) && !$pk)
                    ? (($column['dflt_value'] !== null && !$secret) ? 'VARCHAR(2048)' : 'LONGTEXT')
                    : ('VARCHAR(' . ($c === 'wa_app_secret' ? 2048 : ($c === 'public_url' ? 1024 : ($c === 'template_name' ? 512 : 255))) . ')'));
                $ci = in_array($name . '.' . $c, ['users.email','categories.name'], true);
                $part = mysqlIdentifier($c) . ' ' . $type . ($ci ? ' COLLATE utf8mb4_unicode_ci' : '');
                $part .= ($column['notnull'] || $pk) ? ' NOT NULL' : ' NULL';
                if ($pk && $isInt && $table['auto']) $part .= ' AUTO_INCREMENT';
                if ($column['dflt_value'] !== null && !$secret) $part .= ' DEFAULT ' . $column['dflt_value'];
                $parts[] = $part;
            }
            ksort($primary);
            $parts[] = 'PRIMARY KEY (' . implode(',', $primary) . ')';
            if ($table['auto']) $parts[] = 'KEY auto_id (id)';
            foreach ($table['indexes'] as $i => $index) {
                if ($index['partial']) {
                    if ($name !== 'point_ledger') throw new RuntimeException('Índice parcial desconhecido.');
                    $parts[] = "earn_stay_id BIGINT GENERATED ALWAYS AS (CASE WHEN kind='earn' THEN stay_id ELSE NULL END) STORED";
                    $parts[] = 'UNIQUE KEY ix_' . $i . ' (tenant_id,earn_stay_id)';
                } else {
                    $cols = implode(',', array_map('mysqlIdentifier', $index['columns']));
                    $parts[] = ($index['unique'] ? 'UNIQUE ' : '') . 'KEY ix_' . $i . ' (tenant_id,' . $cols . ')';
                }
            }
            foreach ($table['checks'] as $i => $check) {
                $constraint = 'cp_ck_' . substr(hash('sha256', 'shared:' . $name . ':' . $i), 0, 20);
                $parts[] = 'CONSTRAINT ' . mysqlIdentifier($constraint) . ' CHECK (' . $check . ')';
            }
            $db->nativeExec('CREATE TABLE IF NOT EXISTS ' . mysqlIdentifier('cp_s_' . $name) . ' (' .
                implode(',', $parts) . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
        }
        foreach ($schema['tables'] as $name => $table) foreach ($table['foreign'] as $fk) {
            $constraint = 'cp_fk_' . substr(hash('sha256', 'shared:' . $name . ':' . $fk['column']), 0, 24);
            $q = $db->nativeQuery("SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS
                WHERE CONSTRAINT_SCHEMA=DATABASE() AND CONSTRAINT_NAME='$constraint'");
            if ((int) $q->fetchColumn()) continue;
            $db->nativeExec('ALTER TABLE ' . mysqlIdentifier('cp_s_' . $name) . ' ADD CONSTRAINT ' . mysqlIdentifier($constraint) .
                ' FOREIGN KEY (tenant_id,' . mysqlIdentifier($fk['column']) . ') REFERENCES ' .
                mysqlIdentifier('cp_s_' . $fk['table']) . ' (tenant_id,' . mysqlIdentifier($fk['target']) . ')');
        }
        $db->nativeExec("INSERT INTO cp_schema_versions(scope,version) VALUES ('shared_schema',2)
            ON DUPLICATE KEY UPDATE version=2");
        mysqlEnsureSurveyQuestions($db);
    } finally {
        $db->nativeQuery("SELECT RELEASE_LOCK($lock)");
    }
}

function mysqlEnsureSurveyQuestions(CashplusMysql $db): void
{
    foreach (['cp_s_settings' => 'survey_questions', 'cp_s_surveys' => 'answers_json'] as $table => $column) {
        $q = $db->nativePrepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?');
        $q->execute([$table, $column]);
        if (!(int) $q->fetchColumn()) {
            $db->nativeExec('ALTER TABLE ' . mysqlIdentifier($table) . ' ADD COLUMN ' . mysqlIdentifier($column) . ' LONGTEXT NULL');
        }
    }
    $db->nativeExec("UPDATE cp_schema_versions SET version=3 WHERE scope='shared_schema'");
    mysqlEnsureStayPrograms($db);
}

function mysqlEnsureStayPrograms(CashplusMysql $db): void
{
    $columns = [
        'cp_s_categories'=>['min_nights'=>'BIGINT NULL'],
        'cp_s_cashback_rules'=>['starts_on'=>'VARCHAR(10) NULL','ends_on'=>'VARCHAR(10) NULL'],
        'cp_s_stays'=>['arrival_date'=>'VARCHAR(10) NULL','reservation_external_id'=>'VARCHAR(255) NULL'],
    ];
    foreach ($columns as $table=>$fields) foreach ($fields as $column=>$definition) {
        $q = $db->nativePrepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?');
        $q->execute([$table,$column]);
        if (!(int) $q->fetchColumn()) $db->nativeExec('ALTER TABLE ' . mysqlIdentifier($table) . ' ADD COLUMN ' . mysqlIdentifier($column) . ' ' . $definition);
    }
    $db->nativeExec("UPDATE cp_schema_versions SET version=4 WHERE scope='shared_schema'");
}

function mysqlSeedSharedTenant(CashplusMysql $db): void
{
    $seeds = (require __DIR__ . '/mysql-schema.php')['tenant']['seeds'];
    foreach ($seeds as $table => $rows) foreach ($rows as $row) {
        $cols = array_keys($row);
        $q = $db->prepare('INSERT OR IGNORE INTO ' . $table . ' (' .
            implode(',', array_map('mysqlIdentifier', $cols)) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')');
        $q->execute(array_values($row));
    }
}

function mysqlSharedDigest(CashplusMysql $db, string $table, array $definition, ?string $tenantId): array
{
    $columns = $definition['columns'];
    $names = implode(',', array_map(static fn($c) => mysqlIdentifier($c['name']), $columns));
    $pk = array_values(array_filter($columns, static fn($c) => (int) $c['pk'] > 0));
    usort($pk, static fn($a,$b) => $a['pk'] <=> $b['pk']);
    $order = implode(',', array_map(static fn($c) => mysqlIdentifier($c['name']), $pk));
    if ($order === '') throw new RuntimeException('Tabela sem chave primária.');
    $where = $tenantId === null ? '' : ' WHERE tenant_id=' . $db->quote(mysqlTenantId($tenantId));
    $rows = $db->nativeQuery('SELECT ' . $names . ' FROM ' . mysqlIdentifier($table) . $where . ' ORDER BY ' . $order);
    $hash = hash_init('sha256'); $count = 0;
    while ($row = $rows->fetch(PDO::FETCH_ASSOC)) {
        $values = [];
        foreach ($columns as $c) {
            $v = $row[$c['name']];
            $values[] = $v === null ? null : (strtoupper($c['type']) === 'INTEGER' ? (int) $v : (string) $v);
        }
        hash_update($hash, json_encode($values, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
        $count++;
    }
    return [$count, hash_final($hash)];
}

// Rename the old tables in one statement before copying. Old application
// instances can no longer write to them. Archives remain available for rollback.
function mysqlEnsureSharedTenants(CashplusMysql $platform): void
{
    $ready = "SELECT version FROM cp_schema_versions WHERE scope='shared_data'";
    if ((int) ($platform->nativeQuery($ready)->fetchColumn() ?: 0) === 1) return;
    $platform->acquire();
    try {
        if ((int) ($platform->nativeQuery($ready)->fetchColumn() ?: 0) === 1) return;
        if (function_exists('set_time_limit')) @set_time_limit(0);
        ignore_user_abort(true);
        mysqlInstallSharedSchema($platform);
        $schema = (require __DIR__ . '/mysql-schema.php')['tenant']['tables'];
        $existing = array_fill_keys($platform->nativeQuery('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN), true);
        $tenants = queryRows($platform, 'SELECT id FROM tenants ORDER BY id');
        $known = array_fill_keys(array_column($tenants, 'id'), true);
        foreach (array_keys($existing) as $name) {
            if (preg_match('/^cp_[ta]_(legacy|[a-f0-9]{32})_/', $name, $m) && !isset($known[$m[1]])) {
                throw new RuntimeException('Há tabelas antigas sem hotel cadastrado. Revise a origem antes de migrar.');
            }
        }
        $rename = $reverse = [];
        $sources = [];
        foreach ($tenants as $tenant) {
            $id = mysqlTenantId($tenant['id']);
            $old = 'cp_t_' . $id . '_'; $archive = 'cp_a_' . $id . '_';
            $oldCount = $archiveCount = 0;
            foreach ($schema as $table => $_) {
                if (isset($existing[$old . $table])) $oldCount++;
                if (isset($existing[$archive . $table])) $archiveCount++;
            }
            if ($oldCount && $archiveCount) throw new RuntimeException('Migração de hotel em estado misto.');
            if (!$oldCount && !$archiveCount) {
                $n = (int) $platform->nativeQuery('SELECT COUNT(*) FROM cp_s_settings WHERE tenant_id=' . $platform->quote($id))->fetchColumn();
                if ($n === 1) continue;
                throw new RuntimeException('Estrutura anterior do hotel não encontrada.');
            }
            if ($oldCount) {
                $legacy = new CashplusMysql('tenant:' . $id, mysqlConfig(), true);
                mysqlInstallSchema($legacy);
                foreach ($schema as $table => $_) {
                    $rename[] = mysqlIdentifier($old . $table) . ' TO ' . mysqlIdentifier($archive . $table);
                    $reverse[] = mysqlIdentifier($archive . $table) . ' TO ' . mysqlIdentifier($old . $table);
                }
            } elseif ($archiveCount !== count($schema)) {
                throw new RuntimeException('Arquivo de migração incompleto.');
            }
            $sources[$id] = $archive;
        }
        if ($rename) $platform->nativeExec('RENAME TABLE ' . implode(', ', $rename));
        $platform->nativeExec('SET FOREIGN_KEY_CHECKS=0');
        try {
            $platform->beginTransaction();
            try {
                foreach ($sources as $id => $archive) {
                    $literal = $platform->quote($id);
                    foreach ($schema as $table => $definition) {
                        $dest = mysqlIdentifier('cp_s_' . $table);
                        $src = $archive . $table;
                        $n = (int) $platform->nativeQuery("SELECT COUNT(*) FROM $dest WHERE tenant_id=$literal")->fetchColumn();
                        if ($n !== 0) throw new RuntimeException('Destino de migração não está vazio.');
                        $cols = implode(',', array_map(static fn($c) => mysqlIdentifier($c['name']), $definition['columns']));
                        $platform->nativeExec("INSERT INTO $dest (tenant_id,$cols) SELECT $literal,$cols FROM " . mysqlIdentifier($src));
                        if (mysqlSharedDigest($platform, $src, $definition, null) !==
                            mysqlSharedDigest($platform, 'cp_s_' . $table, $definition, $id)) {
                            throw new RuntimeException('Verificação de migração falhou em ' . $table . '.');
                        }
                    }
                }
                foreach ($schema as $table => $definition) foreach ($definition['foreign'] as $fk) {
                    $child = mysqlIdentifier('cp_s_' . $table); $parent = mysqlIdentifier('cp_s_' . $fk['table']);
                    $col = mysqlIdentifier($fk['column']); $key = mysqlIdentifier($fk['target']);
                    $n = $platform->nativeQuery("SELECT COUNT(*) FROM $child c LEFT JOIN $parent p
                        ON p.tenant_id=c.tenant_id AND p.$key=c.$col WHERE c.$col IS NOT NULL AND p.$key IS NULL")->fetchColumn();
                    if ((int) $n) throw new RuntimeException('Referência inválida na migração de ' . $table . '.');
                }
                $platform->nativeExec("UPDATE cp_s_settings SET program_name='Multicash Hotel' WHERE program_name='Cashplus Hotel'");
                $platform->nativeExec("INSERT INTO cp_schema_versions(scope,version) VALUES ('shared_data',1)
                    ON DUPLICATE KEY UPDATE version=1");
                $platform->commit();
            } catch (Throwable $e) {
                if ($platform->inTransaction()) $platform->rollBack();
                if ($reverse) {
                    try {
                        // A lost connection during COMMIT may leave its outcome unknown.
                        // Restore names only when the server confirms the marker is absent.
                        if (!(int) ($platform->nativeQuery($ready)->fetchColumn() ?: 0)) {
                            $platform->nativeExec('RENAME TABLE ' . implode(', ', $reverse));
                        }
                    } catch (Throwable $restore) {
                        error_log('Multicash: estado da migração requer verificação antes de renomear arquivos.');
                    }
                }
                throw $e;
            }
        } finally { $platform->nativeExec('SET FOREIGN_KEY_CHECKS=1'); }
    } finally { $platform->release(); }
}
