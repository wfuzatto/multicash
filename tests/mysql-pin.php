<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__) . '/app/mysql.php';
$config = mysqlConfig();
if (getenv('CASHPLUS_TEST_MYSQL') !== '1' || !in_array($config['host'] ?? '', ['127.0.0.1','localhost'], true) ||
    !preg_match('/^cashplus_test_[a-z0-9_]+$/D', (string) ($config['database'] ?? '')) || empty($config['pin'])) {
    fwrite(STDERR, "Use um banco local de teste com TLS e impressão digital.\n"); exit(1);
}
try {
    $wrong = $config; $wrong['pin'] = str_repeat($config['pin'][0] === '0' ? '1' : '0', 64);
    try { new MulticashMysql('platform', $wrong); throw new LogicException('Aceitou certificado incorreto.'); }
    catch (LogicException $e) { throw $e; }
    catch (RuntimeException $e) {}
    $db = new MulticashMysql('platform', $config);
    $q = $db->prepare('SELECT ? AS value, ? AS empty_value, ? AS null_value');
    $q->execute(["ação ' ? \\ teste", '', null]);
    $row = $q->fetch();
    if ($row['value'] !== "ação ' ? \\ teste" || $row['empty_value'] !== '' || $row['null_value'] !== null) {
        throw new RuntimeException('Parâmetros inválidos.');
    }
    $db->beginTransaction();
    if (!$db->inTransaction()) throw new RuntimeException('Transação inválida.');
    $db->rollBack();
    echo "TLS com impressão digital validado.\n";
} catch (Throwable $e) { fwrite(STDERR, "Falha no teste TLS fixado.\n"); exit(1); }
