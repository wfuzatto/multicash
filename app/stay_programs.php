<?php
declare(strict_types=1);

// Nights are hotel calendar dates in [arrival, checkout). Overlapping rooms count once.
function countUniqueNights(array $intervals): int
{
    $valid = [];
    foreach ($intervals as [$start,$end]) {
        if ($start !== null && $end !== null && $start < $end) $valid[] = [$start,$end];
    }
    usort($valid, static fn($a,$b) => strcmp($a[0], $b[0]));
    $merged = [];
    foreach ($valid as [$start,$end]) {
        $last = count($merged)-1;
        if ($last >= 0 && $start <= $merged[$last][1]) {
            if ($end > $merged[$last][1]) $merged[$last][1] = $end;
        } else $merged[] = [$start,$end];
    }
    $n = 0;
    foreach ($merged as [$start,$end]) $n += (int) (new DateTimeImmutable($start))->diff(new DateTimeImmutable($end))->days;
    return $n;
}

function customerNights(PDO $db, int $customer, ?string $arrival = null, ?string $checkout = null): int
{
    $rows = queryRows($db, 'SELECT s.arrival_date,s.checkout_date FROM stays s WHERE s.customer_id=? AND s.cancelled=0
        AND s.arrival_date IS NOT NULL AND (s.ledger_id IS NULL OR NOT EXISTS
        (SELECT 1 FROM ledger r WHERE r.reversal_of=s.ledger_id))', [$customer]);
    $intervals = array_map(static fn($r) => [$r['arrival_date'],$r['checkout_date']], $rows);
    if ($arrival !== null && $checkout !== null) $intervals[] = [$arrival,$checkout];
    return countUniqueNights($intervals);
}

function applyNightCategory(PDO $db, int $customer, ?string $arrival = null, ?string $checkout = null): void
{
    if (!queryOne($db, 'SELECT id FROM categories WHERE active=1 AND min_nights IS NOT NULL LIMIT 1')) {
        executeSql($db, 'UPDATE customers SET category_id=NULL WHERE id=? AND category_id IN
            (SELECT id FROM categories WHERE min_nights IS NOT NULL AND active=0)', [$customer]);
        return;
    }
    $nights = customerNights($db, $customer, $arrival, $checkout);
    $category = queryOne($db, 'SELECT id FROM categories WHERE active=1 AND min_nights IS NOT NULL AND min_nights<=?
        ORDER BY min_nights DESC,id DESC LIMIT 1', [$nights]);
    executeSql($db, 'UPDATE customers SET category_id=? WHERE id=?', [$category['id'] ?? null,$customer]);
}

function reconcileStayHistory(PDO $db, int $stayId, string $reservation, int $actor): void
{
    atomic($db, function () use ($db,$stayId,$reservation,$actor): void {
        $stay = queryOne($db, 'SELECT * FROM stays WHERE id=?', [$stayId]);
        $booking = queryOne($db, 'SELECT * FROM reservations WHERE external_id=?', [$reservation]);
        if (!$stay || !$booking || $stay['cancelled'] || $booking['status'] === 'cancelled' ||
            $stay['arrival_date'] !== null || (int) $stay['customer_id'] !== (int) $booking['customer_id'] ||
            $booking['arrival_date'] > $stay['checkout_date'] ||
            queryOne($db, 'SELECT id FROM stays WHERE reservation_external_id=? AND id!=?', [$reservation,$stayId])) {
            throw new ValidationException('Reserva incompatível ou já vinculada à estadia.');
        }
        executeSql($db, 'UPDATE stays SET arrival_date=?,reservation_external_id=? WHERE id=?',
            [$booking['arrival_date'],$reservation,$stayId]);
        applyNightCategory($db, (int) $stay['customer_id']);
        auditEvent($db, $actor, 'stay.history_link', ['stay_id'=>$stayId]);
    });
}

function saveAccelerator(PDO $db, array $data, int $actor, ?int $id): void
{
    $name = inputText($data['name'] ?? '', 100);
    $start = validDay($data['starts_on'] ?? '');
    $end = validDay($data['ends_on'] ?? '');
    if ($end < $start) throw new ValidationException('O fim deve ser igual ou posterior ao início.');
    $rate = decimalScaled($data['rate'] ?? '', 10000);
    atomic($db, function () use ($db,$name,$start,$end,$rate,$actor,$id): void {
        if ($id !== null) {
            if (!queryOne($db, 'SELECT id FROM cashback_rules WHERE id=? AND starts_on IS NOT NULL', [$id])) {
                throw new ValidationException('Acelerador não encontrado.');
            }
            executeSql($db, 'UPDATE cashback_rules SET name=?,starts_on=?,ends_on=?,rate_bps=? WHERE id=?', [$name,$start,$end,$rate,$id]);
        } else {
            executeSql($db, 'INSERT INTO cashback_rules(name,rate_bps,starts_on,ends_on) VALUES (?,?,?,?)', [$name,$rate,$start,$end]);
            $id = (int) $db->lastInsertId();
        }
        auditEvent($db, $actor, 'accelerator.save', ['id'=>$id]);
    });
}
