<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__) . '/app/mysql-migration.php';
if (!in_array('--apply', $argv, true)) {
    fwrite(STDERR, "Use --apply para copiar os dados SQLite ao MySQL. Acrescente --activate para ativar após validar.\n");
    exit(1);
}
try {
    $counts = migrateMulticashToMysql(in_array('--activate', $argv, true));
    echo json_encode(['status'=>'copied','counts'=>$counts], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL;
} catch (Throwable $e) {
    // Do not print connection strings or credentials.
    fwrite(STDERR, 'Migração interrompida. Tipo ' . get_class($e) . '. Consulte o log protegido.\n');
    exit(1);
}
