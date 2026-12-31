<?php
declare(strict_types=1);

require_once __DIR__ . '/validation.php';

function desbravadorCheckout(array $row): ?array
{
    if (!array_key_exists('status', $row)) throw new ValidationException('Coluna status ausente.');
    if ($row['status'] !== 'checked_out') return null;
    $stay = inputText($row['stay_id'] ?? '', 108);
    $external = inputText($row['external_customer_id'] ?? '', 108);
    $name = inputText($row['name'] ?? '', 120);
    $total = inputInt($row['total_cents'] ?? '', 1, 999999999);
    $reservation = inputText($row['reservation_id'] ?? '', 100);
    $arrival = validDay($row['arrival_date'] ?? '');
    $day = validDay($row['checkout_date'] ?? '');
    if ($arrival > $day) throw new ValidationException('Período de reserva inválido.');
    if ($day > date('Y-m-d')) throw new ValidationException('Checkout futuro.');
    $customer = ['external_id'=>'desbravador:' . $external,'name'=>$name];
    $cpf = cpfNumber(inputText($row['cpf'] ?? '', 20, false));
    $email = inputText($row['email'] ?? '', 254, false);
    $phone = inputText($row['phone'] ?? '', 30, false);
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) throw new ValidationException('E-mail inválido.');
    if ($cpf !== '') $customer['cpf'] = $cpf;
    if ($email !== '') $customer['email'] = $email;
    if ($phone !== '') $customer['phone'] = phoneNumber($phone);
    return ['status'=>'checked_out','stay_id'=>'desbravador:' . $stay,'total_cents'=>$total,
        'stay_type'=>inputText($row['stay_type'] ?? '', 80),'checkout_date'=>$day,
        'reservation_external_id'=>'desbravador:' . $reservation,
        '_arrival_date'=>$arrival,'_holder'=>$customer];
}

function desbravadorApiUrl(string $base): string
{
    $parts = parse_url($base);
    if (!filter_var($base, FILTER_VALIDATE_URL) || !$parts || empty($parts['host']) ||
        isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment']) ||
        (($parts['scheme'] ?? '') !== 'https' && !(($parts['scheme'] ?? '') === 'http' &&
            in_array($parts['host'], ['localhost','127.0.0.1'], true)))) {
        throw new ValidationException('Use a URL HTTPS da instalação ou HTTP em localhost.');
    }
    return rtrim($base, '/') . '/?api=checkout';
}

function desbravadorSend(string $url, string $key, array $payload): int
{
    if (!preg_match('/^[a-f0-9]{64}$/D', $key)) throw new ValidationException('Chave de API inválida.');
    $curl = curl_init($url);
    if (!$curl) throw new RuntimeException('Falha ao iniciar a conexão.');
    curl_setopt_array($curl, [CURLOPT_POST=>true, CURLOPT_RETURNTRANSFER=>true, CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_CONNECTTIMEOUT=>10, CURLOPT_TIMEOUT=>30, CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2,
        CURLOPT_HTTPHEADER=>['Content-Type: application/json','Authorization: Bearer ' . $key],
        CURLOPT_POSTFIELDS=>json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
    $response = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);
    if ($response === false) throw new RuntimeException('Falha de conexão com o Multicash.');
    return $status;
}
