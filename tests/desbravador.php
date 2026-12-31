<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__) . '/app/desbravador.php';

function checkBridge(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}
$row = ['status'=>'checked_out','stay_id'=>'hotel1:123','external_customer_id'=>'456','name'=>'Hóspede Teste',
    'total_cents'=>'125000','stay_type'=>'Hospedagem','checkout_date'=>date('Y-m-d'),
    'reservation_id'=>'res:123','arrival_date'=>date('Y-m-d', time()-86400)];
$payload = desbravadorCheckout($row);
checkBridge($payload['stay_id'] === 'desbravador:hotel1:123' && $payload['total_cents'] === 125000 &&
    $payload['_holder']['external_id'] === 'desbravador:456' && $payload['reservation_external_id'] === 'desbravador:res:123', 'Mapeamento inválido.');
checkBridge(desbravadorCheckout(array_merge($row, ['status'=>'confirmed'])) === null, 'Estadia aberta foi aceita.');
foreach ([['total_cents'=>'0'],['checkout_date'=>'2099-12-31'],['external_customer_id'=>''],['cpf'=>'11111111111']] as $bad) {
    try { desbravadorCheckout(array_merge($row, $bad)); $rejected = false; }
    catch (ValidationException $e) { $rejected = true; }
    checkBridge($rejected, 'Registro inválido foi aceito.');
}
checkBridge(desbravadorApiUrl('https://exemplo.com/cashplus/') === 'https://exemplo.com/cashplus/?api=checkout', 'URL inválida.');
try { desbravadorApiUrl('http://exemplo.com/'); $rejected = false; } catch (ValidationException $e) { $rejected = true; }
checkBridge($rejected, 'HTTP externo foi aceito.');
echo "Integração Desbravador, validação local aprovada.\n";
