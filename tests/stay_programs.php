<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/app/integration_operations.php';

testCase('Diárias únicas, titular e acelerador por período', function (): void {
    [$db,$service,$holder] = fixture();
    $other = $service->saveCustomer(['name'=>'Outro hóspede']);
    saveCategory($db, ['name'=>'Bronze','min_nights'=>'0'], 1);
    saveCategory($db, ['name'=>'Prata','min_nights'=>'3'], 1);
    $prata = (int) queryOne($db, "SELECT id FROM categories WHERE name='Prata'")['id'];
    saveRule($db, ['name'=>'Prata','category_id'=>$prata,'rate'=>'8'], 1, null);
    $today = date('Y-m-d');
    $start = date('Y-m-d', time()-3*86400);
    $overlap = date('Y-m-d', time()-2*86400);
    saveReservation($db, ['external_id'=>'res-1','customer_id'=>$holder,'arrival_date'=>$start,'status'=>'checked_out']);
    $payload = ['status'=>'checked_out','stay_id'=>'stay-1','reservation_external_id'=>'res-1',
        'total_cents'=>100000,'stay_type'=>'Hotel','checkout_date'=>$today];
    invalid(fn() => integrationExecute($db, 'checkout', $payload + ['customer_id'=>$other]));
    invalid(fn() => integrationExecute($db, 'checkout', array_diff_key($payload, ['reservation_external_id'=>true])));
    saveAccelerator($db, ['name'=>'Férias','starts_on'=>$today,'ends_on'=>$today,'rate'=>'12'], 1, null);
    $result = integrationExecute($db, 'checkout', $payload);
    same(12000, $result['cashback_cents']);
    same($result['stay_id'], integrationExecute($db, 'checkout', $payload)['stay_id']);
    invalid(fn() => integrationExecute($db, 'checkout', array_replace($payload, ['stay_id'=>'outro-quarto'])));
    same(3, customerNights($db, $holder));
    same($prata, (int) queryOne($db, 'SELECT category_id FROM customers WHERE id=?', [$holder])['category_id']);
    saveReservation($db, ['external_id'=>'res-2','customer_id'=>$holder,'arrival_date'=>$overlap,'status'=>'checked_out']);
    integrationExecute($db, 'checkout', array_replace($payload, ['stay_id'=>'stay-2','reservation_external_id'=>'res-2']));
    same(3, customerNights($db, $holder));
    same(0, customerNights($db, $other));
    invalid(fn() => saveReservation($db, ['external_id'=>'res-1','customer_id'=>$other,'arrival_date'=>$start,'status'=>'checked_out']));
    invalid(fn() => saveAccelerator($db, ['name'=>'Inválido','starts_on'=>$today,'ends_on'=>$start,'rate'=>'10'], 1, null));
});

testCase('Taxa de perfil fora do acelerador e períodos sem sobreposição', function (): void {
    [$db,$service,$holder] = fixture();
    $today = date('Y-m-d');
    $start = date('Y-m-d', time()-4*86400);
    saveCategory($db, ['name'=>'Prata','min_nights'=>'3'], 1);
    $category = (int) queryOne($db, 'SELECT id FROM categories')['id'];
    saveRule($db, ['name'=>'Prata','category_id'=>$category,'rate'=>'8'], 1, null);
    saveAccelerator($db, ['name'=>'Futuro','starts_on'=>date('Y-m-d', time()+86400),
        'ends_on'=>date('Y-m-d', time()+2*86400),'rate'=>'20'], 1, null);
    saveReservation($db, ['external_id'=>'res','customer_id'=>$holder,'arrival_date'=>$start,'status'=>'checked_out']);
    $result = integrationExecute($db, 'checkout', ['status'=>'checked_out','stay_id'=>'s','reservation_external_id'=>'res',
        'total_cents'=>100000,'stay_type'=>'Hotel','checkout_date'=>$today]);
    same(8000, $result['cashback_cents']);
    same(4, countUniqueNights([['2026-01-01','2026-01-04'],['2026-01-02','2026-01-05']]));
});
