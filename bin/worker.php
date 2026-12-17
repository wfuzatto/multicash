<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once dirname(__DIR__) . '/app/worker.php';
try {
    $db = connectDatabase();
    queueScheduled($db);
    $result = in_array('--queue-only', $argv, true) ? ['queue_only' => true] : processOutbox($db);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, "Falha ao processar a fila.\n");
    exit(1);
}
