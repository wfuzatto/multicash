<?php
declare(strict_types=1);

function hotelMetrics(PDO $db, string $from): array
{
    $valid = 's.cancelled=0 AND s.checkout_date>=? AND (s.ledger_id IS NULL OR NOT EXISTS
        (SELECT 1 FROM ledger r WHERE r.reversal_of=s.ledger_id))';
    $stay = queryOne($db, "SELECT COUNT(*) AS stays,COALESCE(SUM(s.total_cents),0) AS revenue,
        COUNT(DISTINCT s.customer_id) AS customers FROM stays s WHERE $valid", [$from]);
    $visits = queryOne($db, "SELECT COALESCE(SUM(n),0) AS visits,COALESCE(SUM(CASE WHEN n>1 THEN 1 ELSE 0 END),0) AS repeat_count
        FROM (SELECT s.customer_id,COUNT(DISTINCT s.checkout_date) AS n FROM stays s WHERE $valid GROUP BY s.customer_id) AS visit_counts", [$from]);
    $cash = queryOne($db, "SELECT COALESCE(SUM(CASE WHEN l.kind='credit' THEN l.cents
        WHEN l.kind='reversal' AND original.kind='credit' THEN l.cents ELSE 0 END),0) AS credit_total,
        COALESCE(SUM(CASE WHEN l.kind='redeem' THEN -l.cents
        WHEN l.kind='reversal' AND original.kind='redeem' THEN -l.cents ELSE 0 END),0) AS redeem_total
        FROM ledger l LEFT JOIN ledger original ON original.id=l.reversal_of WHERE date(l.created_at,'-3 hours')>=?", [$from]);
    $nps = queryOne($db, 'SELECT COUNT(*) AS total,COALESCE(SUM(CASE WHEN v.score>=9 THEN 1 WHEN v.score<=6 THEN -1 ELSE 0 END),0) AS net
        FROM surveys v JOIN stays s ON s.id=v.stay_id WHERE s.cancelled=0 AND s.checkout_date>=?', [$from]);
    $fromUtc = (new DateTimeImmutable($from . ' 00:00:00', new DateTimeZone('America/Sao_Paulo')))
        ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    $redeemers = queryOne($db, "SELECT COUNT(DISTINCT l.customer_id) AS n FROM ledger l
        WHERE l.kind='redeem' AND l.created_at>=?
        AND NOT EXISTS (SELECT 1 FROM ledger r WHERE r.reversal_of=l.id)", [$fromUtc]);
    $scores = queryOne($db, 'SELECT COALESCE(SUM(CASE WHEN v.score>=9 THEN 1 ELSE 0 END),0) AS promoters,
        COALESCE(SUM(CASE WHEN v.score BETWEEN 7 AND 8 THEN 1 ELSE 0 END),0) AS neutrals,
        COALESCE(SUM(CASE WHEN v.score<=6 THEN 1 ELSE 0 END),0) AS detractors
        FROM surveys v JOIN stays s ON s.id=v.stay_id WHERE s.cancelled=0 AND s.checkout_date>=?', [$from]);
    $lifetime = queryOne($db, 'SELECT COALESCE(SUM(s.total_cents),0) AS revenue,COUNT(DISTINCT s.customer_id) AS customers
        FROM stays s WHERE s.cancelled=0 AND (s.ledger_id IS NULL OR NOT EXISTS
        (SELECT 1 FROM ledger r WHERE r.reversal_of=s.ledger_id))');
    $referrals = queryOne($db, "SELECT COUNT(*) AS n FROM customers WHERE referred_by IS NOT NULL AND created_at>=?", [$fromUtc]);
    $customers = (int) $stay['customers'];
    return [
        'stays' => (int) $stay['stays'], 'revenue' => (int) $stay['revenue'], 'customers' => $customers,
        'visits' => (int) $visits['visits'],
        'frequency' => $customers ? round((int) $visits['visits'] / $customers, 2) : 0,
        'return_rate' => $customers ? round((int) $visits['repeat_count'] * 100 / $customers, 1) : 0,
        'generated' => (int) $cash['credit_total'], 'used' => (int) $cash['redeem_total'],
        'nps' => (int) $nps['total'] ? round((int) $nps['net'] * 100 / (int) $nps['total'], 1) : null,
        'surveys' => (int) $nps['total'], 'redeemers' => (int) $redeemers['n'],
        'referrals' => (int) $referrals['n'],
        'ltv' => (int) $lifetime['customers'] ? (int) round($lifetime['revenue'] / $lifetime['customers']) : null,
        'promoters' => (int) $scores['promoters'], 'neutrals' => (int) $scores['neutrals'],
        'detractors' => (int) $scores['detractors'],
    ];
}

function campaignMetrics(PDO $db, int $id): array
{
    $campaign = queryOne($db, 'SELECT * FROM campaigns WHERE id=?', [$id]);
    $data = queryOne($db, 'SELECT COUNT(*) AS stays,COALESCE(SUM(s.total_cents),0) AS revenue,
        COALESCE(SUM(s.credit_cents),0) AS cashback FROM stays s WHERE s.campaign_id=? AND s.cancelled=0 AND
        (s.ledger_id IS NULL OR NOT EXISTS (SELECT 1 FROM ledger r WHERE r.reversal_of=s.ledger_id))', [$id]);
    $cost = (int) ($campaign['cost_cents'] ?? 0) + (int) $data['cashback'];
    return $data + ['cost' => $cost, 'roi' => $cost ? round(((int) $data['revenue'] - $cost) * 100 / $cost, 1) : null];
}

function exportCsv(PDO $db, string $type): never
{
    $queries = [
        'ledger' => ['SELECT l.id,c.name AS cliente,l.kind AS tipo,l.cents AS centavos,l.description AS descricao,l.created_at AS data
            FROM ledger l JOIN customers c ON c.id=l.customer_id ORDER BY l.id', ['ID','Cliente','Tipo','Centavos','Descrição','Data UTC']],
        'customers' => ['SELECT id,name,cpf,email,phone,external_id,category_id,created_at FROM customers ORDER BY id',
            ['ID','Nome','CPF','E-mail','Telefone','ID PMS','Categoria','Data UTC']],
        'stays' => ['SELECT s.external_id,c.name,s.stay_type,s.total_cents,s.checkout_date,s.rate_bps,s.credit_cents
            FROM stays s JOIN customers c ON c.id=s.customer_id ORDER BY s.id',
            ['Estadia','Cliente','Tipo','Total centavos','Checkout','Taxa (pontos-base)','Cashback centavos']],
        'surveys' => ['SELECT s.external_id,v.score,v.comment,v.created_at FROM surveys v JOIN stays s ON s.id=v.stay_id ORDER BY v.id',
            ['Estadia','Nota','Comentário','Data UTC']],
    ];
    if (!isset($queries[$type])) {
        http_response_code(404);
        exit;
    }
    [$sql,$headers] = $queries[$type];
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="multicash-' . $type . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, $headers, ';', '"', '');
    $stmt = $db->query($sql);
    while ($row = $stmt->fetch(PDO::FETCH_NUM)) {
        $row = array_map(function ($value) {
            $text = (string) $value;
            return preg_match('/^[\s]*[=+\-@\t\r]/u', $text) ? "'" . $text : $text;
        }, $row);
        fputcsv($out, $row, ';', '"', '');
    }
    fclose($out);
    exit;
}
