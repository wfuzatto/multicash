<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__) . '/app/tenancy.php';
require_once dirname(__DIR__) . '/app/mysql-archive.php';

if ($argc < 3 || !in_array($argv[1], ['--verify','--restore'], true) ||
    !preg_match('/^(?:multicash|cashplus)-archive-[a-f0-9]{40}\.cpa$/D', $argv[2]) ||
    ($argv[1] === '--restore' && ($argv[3] ?? '') !== '--confirm')) {
    fwrite(STDERR, "Uso: php bin/mysql-archive.php --verify arquivo.cpa\n" .
        "     php bin/mysql-archive.php --restore arquivo.cpa --confirm\n");
    exit(1);
}
try {
    $directory = multicashEnv('ARCHIVE_DIR') ?: dirname(__DIR__) . '/storage';
    $path = rtrim($directory, '/\\') . '/' . $argv[2];
    $key = mysqlArchiveKey();
    $tables = mysqlArchiveRead($path, $key);
    if (!$tables) throw new RuntimeException('Backup sem tabelas.');
    if ($argv[1] === '--restore') {
        if (!mysqlConfigured()) throw new RuntimeException('MySQL não configurado.');
        mysqlArchiveRestore(mysqlOpen('platform'), $path, $key);
    }
    echo count($tables) . ($argv[1] === '--restore' ? " tabelas restauradas.\n" : " tabelas verificadas.\n");
} catch (Throwable $e) {
    fwrite(STDERR, "Operação interrompida. Verifique a configuração e o backup.\n");
    exit(1);
}
