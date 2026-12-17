<?php
declare(strict_types=1);

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/validation.php';
require_once __DIR__ . '/notifications.php';

function pointBalance(PDO $db, int $customer): int
{
    return (int) queryOne($db, 'SELECT COALESCE(SUM(points),0) AS n FROM point_ledger WHERE customer_id=?', [$customer])['n'];
}

function pointEntry(PDO $db, int $customer, string $kind, int $points, string $description,
    ?int $stay = null, ?int $reversal = null): int
{
    executeSql($db, 'INSERT INTO point_ledger(customer_id,kind,points,stay_id,reversal_of,description,created_at)
        VALUES (?,?,?,?,?,?,?)', [$customer,$kind,$points,$stay,$reversal,$description,utcNow()]);
    return (int) $db->lastInsertId();
}

function awardStayPoints(PDO $db, int $stay, int $customer, int $total): void
{
    $rate = (int) queryOne($db, 'SELECT points_per_real FROM settings WHERE id=1')['points_per_real'];
    $points = intdiv($total * $rate, 100);
    if ($points > 0) {
        pointEntry($db, $customer, 'earn', $points, 'Pontos da estadia #' . $stay, $stay);
    }
}

function reverseStayPoints(PDO $db, int $stay): void
{
    $entry = queryOne($db, "SELECT * FROM point_ledger WHERE stay_id=? AND kind='earn'", [$stay]);
    if (!$entry || queryOne($db, 'SELECT id FROM point_ledger WHERE reversal_of=?', [$entry['id']])) return;
    if (pointBalance($db, (int) $entry['customer_id']) < (int) $entry['points']) {
        throw new ValidationException('Os pontos da estadia já foram utilizados.');
    }
    pointEntry($db, (int) $entry['customer_id'], 'reversal', -(int) $entry['points'],
        'Estorno dos pontos da estadia #' . $stay, $stay, (int) $entry['id']);
}

function savePointReward(PDO $db, array $data, int $actor, ?int $id): void
{
    $name = inputText($data['name'] ?? '', 120);
    $description = inputText($data['description'] ?? '', 1000, false);
    $cost = inputInt($data['cost'] ?? '', 1, 1000000000);
    $stock = ($data['stock'] ?? '') === '' ? null : inputInt($data['stock'], 0, 1000000000);
    atomic($db, function () use ($db,$name,$description,$cost,$stock,$actor,$id): void {
        if ($id !== null) {
            if (!executeSql($db, 'UPDATE point_rewards SET name=?,description=?,cost=?,stock=? WHERE id=?',
                [$name,$description,$cost,$stock,$id])) throw new ValidationException('Prêmio não encontrado.');
        } else {
            executeSql($db, 'INSERT INTO point_rewards(name,description,cost,stock) VALUES (?,?,?,?)', [$name,$description,$cost,$stock]);
            $id = (int) $db->lastInsertId();
        }
        auditEvent($db, $actor, 'reward.save', ['id' => $id]);
    });
}

function redeemPointReward(PDO $db, int $customer, int $reward, string $key, ?int $actor): array
{
    $key = inputText($key, 150);
    return atomic($db, function () use ($db,$customer,$reward,$key,$actor): array {
        $existing = queryOne($db, 'SELECT * FROM vouchers WHERE request_key=?', [$key]);
        if ($existing) {
            if ((int) $existing['customer_id'] !== $customer || (int) $existing['reward_id'] !== $reward) {
                throw new ValidationException('Chave já utilizada com outros dados.');
            }
            return $existing;
        }
        $person = queryOne($db, 'SELECT * FROM customers WHERE id=?', [$customer])
            ?? throw new ValidationException('Cliente não encontrado.');
        $item = queryOne($db, 'SELECT * FROM point_rewards WHERE id=? AND active=1', [$reward]);
        if (!$item || ($item['stock'] !== null && (int) $item['stock'] < 1)) {
            throw new ValidationException('Prêmio indisponível.');
        }
        $cost = (int) $item['cost'];
        if (pointBalance($db, $customer) < $cost) throw new ValidationException('Saldo de pontos insuficiente.');
        $ledger = pointEntry($db, $customer, 'redeem', -$cost, 'Prêmio ' . $item['name']);
        $reserved = $item['stock'] === null ? 0 : 1;
        if ($reserved) executeSql($db, 'UPDATE point_rewards SET stock=stock-1 WHERE id=?', [$reward]);
        $code = strtoupper(bin2hex(random_bytes(12)));
        executeSql($db, 'INSERT INTO vouchers(customer_id,reward_id,ledger_id,request_key,reward_name,code,reserved_stock,status,created_at)
            VALUES (?,?,?,?,?,?,?,\'issued\',?)', [$customer,$reward,$ledger,$key,$item['name'],$code,$reserved,utcNow()]);
        $id = (int) $db->lastInsertId();
        $settings = queryOne($db, 'SELECT * FROM settings WHERE id=1');
        $cash = (int) queryOne($db, 'SELECT COALESCE(SUM(remaining),0) AS n FROM lots WHERE customer_id=? AND expires_at>?', [$customer,utcNow()])['n'];
        queueNotification($db, 'reward', 'reward:' . $id, $person,
            notificationVars($settings, $person, $cash, ['premio' => $item['name'], 'voucher' => $code]));
        auditEvent($db, $actor, 'reward.redeem', ['voucher_id' => $id]);
        return queryOne($db, 'SELECT * FROM vouchers WHERE id=?', [$id]);
    });
}

function changeVoucher(PDO $db, string $code, bool $cancel, ?int $actor): void
{
    $code = strtoupper(inputText($code, 48));
    atomic($db, function () use ($db,$code,$cancel,$actor): void {
        $v = queryOne($db, "SELECT * FROM vouchers WHERE code=? AND status='issued'", [$code])
            ?? throw new ValidationException('Voucher indisponível.');
        if ($cancel) {
            $entry = queryOne($db, 'SELECT * FROM point_ledger WHERE id=?', [$v['ledger_id']]);
            pointEntry($db, (int) $v['customer_id'], 'reversal', -(int) $entry['points'],
                'Cancelamento de voucher #' . $v['id'], null, (int) $entry['id']);
            if ($v['reserved_stock']) executeSql($db, 'UPDATE point_rewards SET stock=stock+1 WHERE id=? AND stock IS NOT NULL', [$v['reward_id']]);
        }
        executeSql($db, 'UPDATE vouchers SET status=? WHERE id=?', [$cancel ? 'cancelled' : 'used',$v['id']]);
        auditEvent($db, $actor, $cancel ? 'voucher.cancel' : 'voucher.use', ['id' => (int) $v['id']]);
    });
}
