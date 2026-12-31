<?php
declare(strict_types=1);

require_once __DIR__ . '/notifications.php';

function saveReservation(PDO $db, array $data, ?int $actor = null): array
{
    $external = inputText($data['external_id'] ?? '', 120);
    $customer = inputInt($data['customer_id'] ?? '', 1, PHP_INT_MAX);
    $arrival = validDay($data['arrival_date'] ?? '');
    $status = inputText($data['status'] ?? '', 20);
    if (!in_array($status, ['confirmed','cancelled','checked_in','checked_out'], true)) {
        throw new ValidationException('Status de reserva inválido.');
    }
    return atomic($db, function () use ($db,$external,$customer,$arrival,$status,$actor): array {
        if (!queryOne($db, 'SELECT id FROM customers WHERE id=?', [$customer])) {
            throw new ValidationException('Cliente não encontrado.');
        }
        $old = queryOne($db, 'SELECT * FROM reservations WHERE external_id=?', [$external]);
        if ($old && (int) $old['customer_id'] === $customer && $old['arrival_date'] === $arrival && $old['status'] === $status) {
            return $old;
        }
        if ($old && queryOne($db, 'SELECT id FROM stays WHERE reservation_external_id=? AND cancelled=0', [$external]) &&
            ((int) $old['customer_id'] !== $customer || $old['arrival_date'] !== $arrival || $status === 'cancelled')) {
            throw new ValidationException('Reserva com cashback lançado. Estorne a estadia antes de alterar titular, entrada ou cancelar.');
        }
        if ($old) {
            executeSql($db, 'UPDATE reservations SET customer_id=?,arrival_date=?,status=?,revision=revision+1,updated_at=? WHERE id=?',
                [$customer,$arrival,$status,utcNow(),$old['id']]);
            executeSql($db, "UPDATE outbox SET status='skipped',lease_until=NULL,last_error='Reserva alterada.'
                WHERE event_key LIKE ? AND status IN ('pending','processing','failed')", ['prearrival:' . $old['id'] . ':%']);
            $id = (int) $old['id'];
        } else {
            executeSql($db, 'INSERT INTO reservations(external_id,customer_id,arrival_date,status,updated_at) VALUES (?,?,?,?,?)',
                [$external,$customer,$arrival,$status,utcNow()]);
            $id = (int) $db->lastInsertId();
        }
        auditEvent($db, $actor, 'reservation.sync', ['id' => $id, 'status' => $status]);
        return queryOne($db, 'SELECT * FROM reservations WHERE id=?', [$id]);
    });
}

function queuePrearrivals(PDO $db, array $settings): void
{
    $today = date('Y-m-d');
    $until = (new DateTimeImmutable('today'))->modify('+' . (int) $settings['prearrival_days'] . ' days')->format('Y-m-d');
    if (!queryOne($db, "SELECT event FROM notification_templates WHERE event='prearrival' AND enabled=1")) return;
    $reservations = queryRows($db, "SELECT r.*,c.name,c.email,c.phone,c.email_opt_in,c.wa_opt_in,c.portal_token
        FROM reservations r JOIN customers c ON c.id=r.customer_id
        WHERE r.status='confirmed' AND r.arrival_date BETWEEN ? AND ?", [$today,$until]);
    foreach ($reservations as $r) {
        $prefix = 'prearrival:' . $r['id'] . ':' . $r['arrival_date'] . ':' . $r['customer_id'] . ':';
        $balance = (int) queryOne($db, 'SELECT COALESCE(SUM(remaining),0) AS n FROM lots WHERE customer_id=?', [$r['customer_id']])['n'];
        $customer = $r;
        $customer['id'] = $r['customer_id'];
        queueNotification($db, 'prearrival', $prefix . $r['revision'], $customer,
            notificationVars($settings, $customer, $balance, [
                'chegada' => implode('/', array_reverse(explode('-', $r['arrival_date']))),
                'reserva' => $r['external_id'], 'reservation_id' => (int) $r['id'],
                'reservation_revision' => (int) $r['revision'], 'prearrival_prefix' => $prefix
            ]));
    }
}

function classifyReview(string $body): array
{
    $normalized = strtr(mb_strtolower($body, 'UTF-8'), [
        'á'=>'a','à'=>'a','â'=>'a','ã'=>'a','ä'=>'a','é'=>'e','ê'=>'e','í'=>'i',
        'ó'=>'o','ô'=>'o','õ'=>'o','ú'=>'u','ü'=>'u','ç'=>'c'
    ]);
    $positive = ['excelent','otim','maravilhos','agradavel','limpo','limpa','gostei','gostamos','amavel','rapido','recomendo','bom','boa','bons','boas','perfeit'];
    $negative = ['ruim','pessim','horriv','sujo','suja','sujas','barulh','demor','insatisf','terriv','decepcion','problema','fraco','fraca','desagradavel'];
    $topics = [
        'Limpeza' => ['limpez','limp','suj','higien'],
        'Atendimento' => ['atend','recepc','funcionari','equipe','gentil','amavel'],
        'Quarto' => ['quarto','cama','colchao','travesseir','banheiro','arcondicionado'],
        'Alimentação' => ['cafe','comida','restaur','almoco','jantar','refeic','cardapio'],
        'Lazer' => ['piscina','lazer','diversao','recreac','academia'],
        'Ruído' => ['barulh','ruido','silencio','silencios'],
        'Preço' => ['preco','caro','barato','valor','custo'],
        'Infraestrutura' => ['wifi','internet','estacion','elevador','estrutura','manutenc']
    ];
    preg_match_all('/[a-z]+|[.!?;,]/', $normalized, $matches);
    $words = $matches[0];
    $found = [];
    $pos = false;
    $neg = false;
    $prefixMatch = static function (string $word, array $stems): bool {
        foreach ($stems as $stem) if (str_starts_with($word, $stem)) return true;
        return false;
    };
    foreach ($words as $i => $word) {
        foreach ($topics as $label => $stems) if ($prefixMatch($word, $stems)) $found[$label] = true;
        $p = $prefixMatch($word, $positive);
        $n = $prefixMatch($word, $negative);
        if (!$p && !$n) continue;
        $negated = false;
        for ($j = $i - 1; $j >= max(0, $i - 3); $j--) {
            if (preg_match('/^[.!?;,]$/', $words[$j])) break;
            if (in_array($words[$j], ['nao','sem','nunca'], true)) { $negated = true; break; }
        }
        if ($negated) [$p,$n] = [$n,$p];
        $pos = $pos || $p;
        $neg = $neg || $n;
    }
    $sentiment = trim($body) === '' ? 'sem_texto' : ($pos && $neg ? 'misto' : ($pos ? 'positivo' : ($neg ? 'negativo' : 'indefinido')));
    return ['sentiment' => $sentiment, 'topics' => array_keys($found)];
}

function reviewData(array $data): array
{
    $scale = inputInt($data['rating_scale'] ?? 5, 5, 10);
    if (!in_array($scale, [5,10], true)) throw new ValidationException('Escala de nota inválida.');
    $rawRating = $data['rating'] ?? '';
    if (is_float($rawRating) && is_finite($rawRating)) $rawRating = (string) $rawRating;
    $rating = decimalScaled($rawRating, $scale * 100, false);
    $day = validDay($data['review_date'] ?? '');
    if ($day > date('Y-m-d')) throw new ValidationException('A avaliação não pode ter data futura.');
    $body = inputText($data['body'] ?? '', 5000, false);
    if (!mb_check_encoding($body, 'UTF-8')) throw new ValidationException('O texto deve usar UTF-8.');
    $source = inputText($data['source'] ?? '', 80);
    $external = inputText($data['external_id'] ?? '', 120);
    if (!mb_check_encoding($source . $external, 'UTF-8')) throw new ValidationException('A origem e o identificador devem usar UTF-8.');
    return [
        'source' => mb_strtolower($source, 'UTF-8'),
        'external_id' => $external,
        'review_date' => $day, 'rating_hundredths' => $rating, 'rating_scale' => $scale, 'body' => $body
    ];
}

function upsertReview(PDO $db, array $review, ?int $actor): void
{
    executeSql($db, 'INSERT INTO external_reviews(source,external_id,review_date,rating_hundredths,rating_scale,body,updated_at)
        VALUES (?,?,?,?,?,?,?) ON CONFLICT(source,external_id) DO UPDATE SET review_date=excluded.review_date,
        rating_hundredths=excluded.rating_hundredths,rating_scale=excluded.rating_scale,body=excluded.body,updated_at=excluded.updated_at',
        [$review['source'],$review['external_id'],$review['review_date'],$review['rating_hundredths'],$review['rating_scale'],$review['body'],utcNow()]);
    auditEvent($db, $actor, 'review.upsert', ['source' => $review['source'], 'external_id' => $review['external_id']]);
}

function saveReview(PDO $db, array $data, ?int $actor = null): void
{
    $review = reviewData($data);
    atomic($db, fn() => upsertReview($db, $review, $actor));
}

function importReviews(PDO $db, $stream, ?int $actor): int
{
    $header = fgetcsv($stream, 0, ';', '"', '');
    if (!$header) throw new ValidationException('CSV vazio.');
    $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0]);
    $required = ['source','external_id','review_date','rating','body'];
    if (array_diff($required, $header) || array_diff($header, [...$required,'rating_scale']) || count(array_unique($header)) !== count($header)) {
        throw new ValidationException('Cabeçalho CSV inválido.');
    }
    $rows = [];
    while (($row = fgetcsv($stream, 0, ';', '"', '')) !== false) {
        if ($row === [null]) continue;
        if (count($row) !== count($header) || count($rows) >= 1000) throw new ValidationException('CSV inválido ou acima de 1.000 linhas.');
        $rows[] = reviewData(array_combine($header, $row));
    }
    return atomic($db, function () use ($db,$rows,$actor): int {
        foreach ($rows as $row) upsertReview($db, $row, $actor);
        return count($rows);
    });
}

function reviewInsights(PDO $db, string $from): array
{
    $stmt = $db->prepare("SELECT v.id AS record_id,0 AS is_external,'Pesquisa' AS source,CAST(v.id AS TEXT) AS external_id,s.checkout_date AS review_date,
        v.score AS rating,10 AS scale,v.comment AS body FROM surveys v JOIN stays s ON s.id=v.stay_id
        WHERE s.cancelled=0 AND s.checkout_date>=?
        UNION ALL SELECT id AS record_id,1 AS is_external,source,external_id,review_date,rating_hundredths/100.0 AS rating,rating_scale AS scale,body
        FROM external_reviews WHERE review_date>=?
        ORDER BY review_date DESC");
    $stmt->execute([$from,$from]);
    $counts = ['positivo'=>0,'negativo'=>0,'misto'=>0,'indefinido'=>0,'sem_texto'=>0];
    $topics = [];
    $recent = [];
    foreach ($stmt as $row) {
        $analysis = classifyReview($row['body']);
        $counts[$analysis['sentiment']]++;
        foreach ($analysis['topics'] as $topic) $topics[$topic] = ($topics[$topic] ?? 0) + 1;
        if (count($recent) < 200) $recent[] = $row + $analysis;
    }
    arsort($topics);
    return ['counts' => $counts, 'topics' => $topics, 'recent' => $recent];
}
