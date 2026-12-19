<?php
declare(strict_types=1);

$action = $_SERVER['PATH_INFO'] ?? '';
$action = $action !== '' ? trim($action, '/') : ($_GET['action'] ?? '');
if (!is_string($action) || !preg_match('/^[a-z_]{1,32}$/D', $action)) {
    http_response_code(404);
    header('Content-Type: application/json; charset=utf-8');
    echo '{"error":"Operação não encontrada."}';
    exit;
}
$_GET = ['api'=>$action];
require __DIR__ . '/index.php';
