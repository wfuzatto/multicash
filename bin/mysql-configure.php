<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__) . '/app/database.php';

if (!in_array('--check', $argv, true) && !in_array('--stage', $argv, true)) {
    fwrite(STDERR, "Envie a configuração JSON pela entrada padrão. Use --check ou --stage.\n");
    exit(1);
}
try {
    $config = json_decode(stream_get_contents(STDIN), true, 16, JSON_THROW_ON_ERROR);
    if (!is_array($config)) throw new RuntimeException();
    $config['enabled'] = false;
    $db = new MulticashMysql('platform', $config);
    $db->nativeQuery('SELECT 1')->fetchColumn();
    if (in_array('--stage', $argv, true)) {
        if (mysqlConfigured()) throw new RuntimeException('MySQL já está ativo.');
        mysqlWriteConfig($config);
    }
    echo "Conexão MySQL validada." . PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, "Não foi possível validar ou gravar a configuração MySQL.\n");
    exit(1);
}
