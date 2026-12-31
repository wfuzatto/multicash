<?php
declare(strict_types=1);

require_once __DIR__ . '/integration_tokens.php';
require_once __DIR__ . '/integration_validation.php';

function integrationSyncCustomer(PDO $db, array $data): int
{
    $external = inputText($data['external_id'] ?? '', 120);
    $fields = [];
    foreach (['name'=>120,'cpf'=>20,'email'=>254,'phone'=>30] as $field => $max) {
        if (!isset($data[$field])) continue;
        $value = inputText($data[$field], $max, false);
        if ($value === '') continue;
        if ($field === 'cpf') $value = cpfNumber($value);
        if ($field === 'phone') $value = phoneNumber($value);
        if ($field === 'email' && !filter_var($value, FILTER_VALIDATE_EMAIL)) throw new ValidationException('E-mail inválido.');
        $fields[$field] = $value;
    }
    return atomic($db, function () use ($db,$external,$fields): int {
        $old = queryOne($db, 'SELECT * FROM customers WHERE external_id=?', [$external]);
        $id = $old ? (int) $old['id'] : null;
        if (isset($fields['cpf'])) {
            if ($old && $old['cpf'] && $old['cpf'] !== $fields['cpf']) throw new ValidationException('CPF divergente para o identificador externo.');
            if (queryOne($db, 'SELECT id FROM customers WHERE cpf=? AND id!=?', [$fields['cpf'],$id ?? 0])) {
                throw new ValidationException('CPF já vinculado a outro cliente.');
            }
        }
        if (!$old) {
            if (!isset($fields['name'])) throw new ValidationException('Informe o nome do cliente.');
            executeSql($db, 'INSERT INTO customers(name,cpf,email,phone,external_id,portal_token,created_at) VALUES (?,?,?,?,?,?,?)',
                [$fields['name'],$fields['cpf'] ?? null,$fields['email'] ?? null,$fields['phone'] ?? null,$external,bin2hex(random_bytes(32)),utcNow()]);
            $id = (int) $db->lastInsertId();
            auditEvent($db, null, 'customer.pms_create', ['id'=>$id]);
            return $id;
        }
        $updated = array_replace($old, $fields);
        if ($updated['email'] !== $old['email']) $updated['email_opt_in'] = 0;
        if ($updated['phone'] !== $old['phone']) $updated['wa_opt_in'] = 0;
        foreach (['name','cpf','email','phone'] as $field) {
            if ($updated[$field] !== $old[$field]) {
                executeSql($db, 'UPDATE customers SET name=?,cpf=?,email=?,phone=?,email_opt_in=?,wa_opt_in=? WHERE id=?',
                    [$updated['name'],$updated['cpf'],$updated['email'],$updated['phone'],$updated['email_opt_in'],$updated['wa_opt_in'],$id]);
                auditEvent($db, null, 'customer.pms_update', ['id'=>$id]);
                break;
            }
        }
        return $id;
    });
}

function integrationCustomerId(PDO $db, array $data, ?array $token): int
{
    if (isset($data['customer_id'])) return inputInt($data['customer_id'], 1, PHP_INT_MAX);
    if ($token !== null && !integrationAllows($token, 'customer:write')) throw new IntegrationForbidden('Permissão customer:write necessária.');
    $customer = is_array($data['customer'] ?? null) ? $data['customer'] : [];
    return integrationSyncCustomer($db, array_intersect_key($customer, array_flip(['external_id','name','cpf','email','phone'])));
}

function integrationExecute(PDO $db, string $action, array $data, ?array $token = null): array
{
    $contract = integrationContracts()[$action] ?? null;
    if (!$contract) throw new IntegrationNotFound('Operação não encontrada.');
    if ($token !== null && !integrationAllows($token, $contract['scope'])) throw new IntegrationForbidden('Permissão insuficiente.');
    if ($action === 'validate') {
        if ($token === null) throw new IntegrationForbidden('Use um token de integração com permissão de validação.');
        return validateIntegrationPayload($data, $token);
    }
    $service = new Loyalty($db);
    if ($action === 'customer') return ['customer_id'=>integrationSyncCustomer($db, $data)];
    if ($action === 'reservation') {
        $customer = integrationCustomerId($db, $data, $token);
        $reservation = saveReservation($db, ['external_id'=>$data['external_id'] ?? '', 'customer_id'=>$customer,
            'arrival_date'=>$data['arrival_date'] ?? '', 'status'=>$data['status'] ?? '']);
        return ['reservation_id'=>(int) $reservation['id'], 'revision'=>(int) $reservation['revision']];
    }
    if ($action === 'review') {
        saveReview($db, $data);
        return ['ok'=>true];
    }
    if ($action === 'checkout') {
        if (($data['status'] ?? '') !== 'checked_out') throw new ValidationException('Somente estadias com status checked_out são aceitas.');
        $stayId = inputText($data['stay_id'] ?? '', 120);
        $total = inputInt($data['total_cents'] ?? '', 1, 999999999);
        $type = inputText($data['stay_type'] ?? '', 80);
        $day = validDay($data['checkout_date'] ?? '');
        $campaign = empty($data['campaign_id']) ? null : inputInt($data['campaign_id'], 1, PHP_INT_MAX);
        if ($day > date('Y-m-d')) throw new ValidationException('Checkout futuro não permitido.');
        $reservation = inputText($data['reservation_external_id'] ?? '', 120);
        $arrival = isset($data['arrival_date']) ? validDay($data['arrival_date']) : null;
        {
            $booking = queryOne($db, 'SELECT customer_id FROM reservations WHERE external_id=?', [$reservation]);
            if (!$booking) throw new ValidationException('Reserva não encontrada. Sincronize a reserva primeiro.');
            $customer = (int) $booking['customer_id'];
            if (isset($data['customer_id']) || isset($data['customer'])) {
                if (integrationCustomerId($db, $data, $token) !== $customer) throw new ValidationException('Informe o titular da reserva.');
            }
        }
        $stay = $service->checkout($customer, $stayId, $total, $type, $day, $campaign, $arrival, $reservation);
        return ['stay_id'=>(int) $stay['id'],'customer_id'=>$customer,'cashback_cents'=>(int) $stay['credit_cents'],'rate_bps'=>(int) $stay['rate_bps']];
    }
    if ($action === 'balance') {
        $customer = inputInt($data['customer_id'] ?? '', 1, PHP_INT_MAX);
        if (!queryOne($db, 'SELECT id FROM customers WHERE id=?', [$customer])) throw new ValidationException('Cliente não encontrado.');
        return ['customer_id'=>$customer,'balance_cents'=>$service->balanceSnapshot($customer),'points'=>pointBalance($db, $customer)];
    }
    $id = $service->redeem(inputInt($data['customer_id'] ?? '', 1, PHP_INT_MAX),
        inputInt($data['cashback_cents'] ?? '', 1, 999999999), inputInt($data['purchase_cents'] ?? '', 1, 999999999),
        inputText($data['reference'] ?? '', 120), 'api:' . inputText($data['request_id'] ?? '', 150));
    return ['ledger_id'=>$id];
}
