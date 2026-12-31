<?php
declare(strict_types=1);

require_once __DIR__ . '/tenant_context.php';
require_once __DIR__ . '/mysql.php';

date_default_timezone_set('America/Sao_Paulo');

function utcNow(): string
{
    return gmdate('Y-m-d H:i:s');
}

function connectDatabase(?string $path = null): PDO
{
    $path ??= legacyDatabasePath();
    if ($path !== ':memory:' && !is_dir(dirname($path))) {
        throw new RuntimeException('Diretório do banco não encontrado.');
    }
    $db = new PDO('sqlite:' . $path, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $db->exec('PRAGMA foreign_keys = ON');
    $db->exec('PRAGMA busy_timeout = 5000');
    if ($path !== ':memory:') {
        $db->exec('PRAGMA journal_mode = WAL');
    }
    $version = (int) $db->query('PRAGMA user_version')->fetchColumn();
    if ($version > 10) {
        throw new RuntimeException('Versão do banco incompatível.');
    }
    if ($version === 0) {
        atomic($db, function () use ($db): void {
            if ((int) $db->query('PRAGMA user_version')->fetchColumn() === 0) {
                $db->exec(file_get_contents(__DIR__ . '/schema.sql'));
            }
        });
    }
    if ((int) $db->query('PRAGMA user_version')->fetchColumn() === 1) {
        atomic($db, function () use ($db): void {
            if ((int) $db->query('PRAGMA user_version')->fetchColumn() === 1) {
                $db->exec(file_get_contents(__DIR__ . '/migrate-2.sql'));
            }
        });
    }
    if ((int) $db->query('PRAGMA user_version')->fetchColumn() === 2) {
        atomic($db, function () use ($db): void {
            if ((int) $db->query('PRAGMA user_version')->fetchColumn() === 2) {
                $db->exec(file_get_contents(__DIR__ . '/migrate-3.sql'));
            }
        });
    }
    if ((int) $db->query('PRAGMA user_version')->fetchColumn() === 3) {
        atomic($db, function () use ($db): void {
            if ((int) $db->query('PRAGMA user_version')->fetchColumn() === 3) {
                $db->exec(file_get_contents(__DIR__ . '/migrate-4.sql'));
            }
        });
    }
    if ((int) $db->query('PRAGMA user_version')->fetchColumn() === 4) {
        atomic($db, function () use ($db): void {
            if ((int) $db->query('PRAGMA user_version')->fetchColumn() === 4) {
                $db->exec(file_get_contents(__DIR__ . '/migrate-5.sql'));
            }
        });
    }
    if ((int) $db->query('PRAGMA user_version')->fetchColumn() === 5) {
        atomic($db, function () use ($db): void {
            if ((int) $db->query('PRAGMA user_version')->fetchColumn() === 5) {
                $db->exec(file_get_contents(__DIR__ . '/migrate-6.sql'));
            }
        });
    }
    if ((int) $db->query('PRAGMA user_version')->fetchColumn() === 6) {
        atomic($db, function () use ($db): void {
            if ((int) $db->query('PRAGMA user_version')->fetchColumn() === 6) {
                $db->exec(file_get_contents(__DIR__ . '/migrate-7.sql'));
            }
        });
    }
    if ((int) $db->query('PRAGMA user_version')->fetchColumn() === 7) {
        atomic($db, function () use ($db): void {
            if ((int) $db->query('PRAGMA user_version')->fetchColumn() === 7) {
                $db->exec(file_get_contents(__DIR__ . '/migrate-8.sql'));
            }
        });
    }
    if ((int) $db->query('PRAGMA user_version')->fetchColumn() === 8) {
        atomic($db, function () use ($db): void {
            if ((int) $db->query('PRAGMA user_version')->fetchColumn() === 8) {
                $db->exec(file_get_contents(__DIR__ . '/migrate-9.sql'));
            }
        });
    }
    if ((int) $db->query('PRAGMA user_version')->fetchColumn() === 9) {
        atomic($db, function () use ($db): void {
            if ((int) $db->query('PRAGMA user_version')->fetchColumn() === 9) $db->exec(file_get_contents(__DIR__ . '/migrate-10.sql'));
        });
    }
    return $db;
}

function atomic(PDO $db, callable $callback): mixed
{
    if ($db instanceof MulticashMysql) {
        // Match the serialized writes provided by SQLite's BEGIN IMMEDIATE.
        $db->acquire();
        try {
            $db->beginTransaction();
            try {
                $result = $callback();
                $db->commit();
                return $result;
            } catch (Throwable $e) {
                if ($db->inTransaction()) $db->rollBack();
                throw $e;
            }
        } finally { $db->release(); }
    }
    $db->exec('BEGIN IMMEDIATE');
    try {
        $result = $callback();
        $db->exec('COMMIT');
        return $result;
    } catch (Throwable $e) {
        $db->exec('ROLLBACK');
        throw $e;
    }
}

function queryRows(PDO $db, string $sql, array $params = []): array
{
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

function queryOne(PDO $db, string $sql, array $params = []): ?array
{
    return queryRows($db, $sql, $params)[0] ?? null;
}

function executeSql(PDO $db, string $sql, array $params = []): int
{
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    return $stmt->rowCount();
}

function auditEvent(PDO $db, ?int $userId, string $action, array $details = []): void
{
    executeSql($db, 'INSERT INTO audit(user_id,action,details,created_at) VALUES (?,?,?,?)',
        [$userId, $action, json_encode($details, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), utcNow()]);
}
