<?php
declare(strict_types=1);

require_once __DIR__ . '/integration_operations.php';

function apiResponse(int $status, array $data): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit;
}

function handleApi(PDO $db, string $action, ?array $token = null): never
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Allow: POST');
        apiResponse(405, ['error'=>'Método não permitido.']);
    }
    if ($token === null) {
        $settings = queryOne($db, 'SELECT api_key_hash FROM settings WHERE id=1');
        $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
        if (!is_string($auth) || !preg_match('/^Bearer ([a-f0-9]{64})$/D', $auth, $match) || !$settings['api_key_hash'] ||
            !hash_equals($settings['api_key_hash'], hash('sha256', $match[1]))) apiResponse(401, ['error'=>'Não autorizado.']);
    }
    if (!preg_match('~^application/json(?:\s*;|$)~i', $_SERVER['CONTENT_TYPE'] ?? '')) apiResponse(415, ['error'=>'Envie application/json.']);
    $raw = file_get_contents('php://input', false, null, 0, 16385);
    if ($raw === false || strlen($raw) > 16384) apiResponse(413, ['error'=>'Corpo muito grande.']);
    $data = json_decode($raw, true);
    if (!is_array($data) || !str_starts_with(ltrim($raw), '{')) apiResponse(400, ['error'=>'JSON inválido.']);
    try {
        apiResponse(200, integrationExecute($db, $action, $data, $token));
    } catch (IntegrationForbidden $e) {
        apiResponse(403, ['error'=>$e->getMessage()]);
    } catch (IntegrationNotFound $e) {
        apiResponse(404, ['error'=>$e->getMessage()]);
    } catch (ValidationException $e) {
        apiResponse(422, ['error'=>$e->getMessage()]);
    } catch (Throwable $e) {
        error_log('Multicash API: ' . get_class($e));
        apiResponse(500, ['error'=>'Falha interna.']);
    }
}
