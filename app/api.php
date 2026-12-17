<?php
declare(strict_types=1);

function apiResponse(int $status, array $data): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit;
}

function handleApi(PDO $db, string $action): never
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Allow: POST');
        apiResponse(405, ['error' => 'Método não permitido.']);
    }
    $settings = queryOne($db, 'SELECT * FROM settings WHERE id=1');
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if (!preg_match('/^Bearer ([a-f0-9]{64})$/D', $auth, $match) || !$settings['api_key_hash'] ||
        !hash_equals($settings['api_key_hash'], hash('sha256', $match[1]))) {
        apiResponse(401, ['error' => 'Não autorizado.']);
    }
    if (!str_starts_with(strtolower($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json')) {
        apiResponse(415, ['error' => 'Envie application/json.']);
    }
    $raw = file_get_contents('php://input', false, null, 0, 16385);
    if (strlen($raw) > 16384 || !is_array($data = json_decode($raw, true))) {
        apiResponse(400, ['error' => 'JSON inválido ou muito grande.']);
    }
    try {
        $service = new Loyalty($db);
        if ($action === 'reservation') {
            $customer = isset($data['customer_id']) ? inputInt($data['customer_id'], 1, PHP_INT_MAX) :
                $service->pmsCustomer(is_array($data['customer'] ?? null) ? $data['customer'] : []);
            $reservation = saveReservation($db, [
                'external_id' => $data['external_id'] ?? '', 'customer_id' => $customer,
                'arrival_date' => $data['arrival_date'] ?? '', 'status' => $data['status'] ?? ''
            ]);
            apiResponse(200, ['reservation_id' => (int) $reservation['id'], 'revision' => (int) $reservation['revision']]);
        }
        if ($action === 'review') {
            saveReview($db, $data);
            apiResponse(200, ['ok' => true]);
        }
        if ($action === 'checkout') {
            if (($data['status'] ?? '') !== 'checked_out') {
                throw new ValidationException('Somente estadias com status checked_out são aceitas.');
            }
            $stayId = inputText($data['stay_id'] ?? '', 120);
            $total = inputInt($data['total_cents'] ?? '', 1, 999999999);
            $type = inputText($data['stay_type'] ?? '', 80);
            $day = validDay($data['checkout_date'] ?? '');
            $campaign = empty($data['campaign_id']) ? null : inputInt($data['campaign_id'], 1, PHP_INT_MAX);
            if ($day > date('Y-m-d')) throw new ValidationException('Checkout futuro não permitido.');
            $customer = isset($data['customer_id']) ? inputInt($data['customer_id'], 1, PHP_INT_MAX) :
                $service->pmsCustomer(is_array($data['customer'] ?? null) ? $data['customer'] : []);
            $stay = $service->checkout($customer, $stayId, $total, $type, $day, $campaign);
            apiResponse(200, ['stay_id' => (int) $stay['id'], 'customer_id' => $customer,
                'cashback_cents' => (int) $stay['credit_cents'], 'rate_bps' => (int) $stay['rate_bps']]);
        }
        if ($action === 'balance') {
            $customer = inputInt($data['customer_id'] ?? '', 1, PHP_INT_MAX);
            if (!queryOne($db, 'SELECT id FROM customers WHERE id=?', [$customer])) {
                throw new ValidationException('Cliente não encontrado.');
            }
            apiResponse(200, ['customer_id' => $customer, 'balance_cents' => $service->balance($customer),
                'points' => pointBalance($db, $customer)]);
        }
        if ($action === 'redeem') {
            $id = $service->redeem(inputInt($data['customer_id'] ?? '', 1, PHP_INT_MAX),
                inputInt($data['cashback_cents'] ?? '', 1, 999999999), inputInt($data['purchase_cents'] ?? '', 1, 999999999),
                inputText($data['reference'] ?? '', 120), 'api:' . inputText($data['request_id'] ?? '', 150));
            apiResponse(200, ['ledger_id' => $id]);
        }
        apiResponse(404, ['error' => 'Operação não encontrada.']);
    } catch (ValidationException $e) {
        apiResponse(422, ['error' => $e->getMessage()]);
    } catch (Throwable $e) {
        error_log('Cashplus API: ' . get_class($e));
        apiResponse(500, ['error' => 'Falha interna.']);
    }
}
