<?php
declare(strict_types=1);

ini_set('display_errors', '0');
ini_set('log_errors', '1');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'self'; style-src 'self'; script-src 'self'; img-src 'self' data:; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");
header('Cache-Control: no-store');

try {
    require_once __DIR__ . '/app/admin.php';
    require_once __DIR__ . '/app/api.php';
    $db = connectDatabase();
    if (isset($_GET['api'])) {
        handleApi($db, is_string($_GET['api']) ? $_GET['api'] : '');
    }
    require_once __DIR__ . '/app/controller.php';
    runWeb($db);
} catch (Throwable $e) {
    error_log('Cashplus: ' . get_class($e) . ' ' . $e->getMessage());
    http_response_code(500);
    echo 'Não foi possível abrir o Cashplus. Consulte o log do servidor.';
}
