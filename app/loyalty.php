<?php
declare(strict_types=1);

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/validation.php';
require_once __DIR__ . '/survey_questions.php';
require_once __DIR__ . '/stay_programs.php';
require_once __DIR__ . '/customer_tools.php';
require_once __DIR__ . '/notifications.php';
require_once __DIR__ . '/rewards.php';

final class Loyalty
{
    public function __construct(private PDO $db, private ?int $userId = null) {}

    public function settings(): array
    {
        return queryOne($this->db, 'SELECT * FROM settings WHERE id=1');
    }

    private function customer(int $id): array
    {
        return queryOne($this->db, 'SELECT * FROM customers WHERE id=?', [$id])
            ?? throw new ValidationException('Cliente não encontrado.');
    }

    private function entry(int $customer, string $kind, int $cents, string $description,
        ?string $key = null, ?int $reversal = null, int $purchase = 0): int
    {
        executeSql($this->db, 'INSERT INTO ledger
            (customer_id,kind,cents,purchase_cents,description,request_key,reversal_of,user_id,created_at) VALUES (?,?,?,?,?,?,?,?,?)',
            [$customer,$kind,$cents,$purchase,$description,$key,$reversal,$this->userId,utcNow()]);
        return (int) $this->db->lastInsertId();
    }

    private function expireLocked(?int $customer = null): void
    {
        $sql = 'SELECT * FROM lots WHERE remaining>0 AND expires_at<=?';
        $params = [utcNow()];
        if ($customer !== null) {
            $sql .= ' AND customer_id=?';
            $params[] = $customer;
        }
        foreach (queryRows($this->db, $sql, $params) as $lot) {
            $this->entry((int) $lot['customer_id'], 'expire', -(int) $lot['remaining'], 'Expiração do crédito #' . $lot['ledger_id']);
            executeSql($this->db, 'UPDATE lots SET remaining=0 WHERE id=?', [$lot['id']]);
        }
    }

    public function expire(?int $customer = null): void
    {
        atomic($this->db, fn() => $this->expireLocked($customer));
    }

    private function available(int $customer): int
    {
        return (int) queryOne($this->db, 'SELECT COALESCE(SUM(remaining),0) AS n FROM lots WHERE customer_id=?', [$customer])['n'];
    }

    private function creditLocked(int $customer, int $cents, string $description, string $day, ?string $key = null): int
    {
        $ledger = $this->entry($customer, 'credit', $cents, $description, $key);
        $months = (int) $this->settings()['validity_months'];
        $start = new DateTimeImmutable($day . ' 23:59:59', new DateTimeZone('America/Sao_Paulo'));
        $target = $start->modify('first day of this month')->modify('+' . $months . ' months');
        $target = $target->setDate((int) $target->format('Y'), (int) $target->format('m'),
            min((int) $start->format('d'), (int) $target->format('t')));
        $expires = $target->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        executeSql($this->db, 'INSERT INTO lots(customer_id,ledger_id,original,remaining,expires_at) VALUES (?,?,?,?,?)',
            [$customer,$ledger,$cents,$cents,$expires]);
        return $ledger;
    }

    public function balance(int $customer): int
    {
        $this->expire($customer);
        return $this->available($customer);
    }

    // Integration queries must not write expiration entries while reading a balance.
    public function balanceSnapshot(int $customer): int
    {
        return (int) queryOne($this->db, 'SELECT COALESCE(SUM(remaining),0) AS n FROM lots
            WHERE customer_id=? AND expires_at>?', [$customer, utcNow()])['n'];
    }

    public function saveCustomer(array $data, ?int $id = null): int
    {
        $name = inputText($data['name'] ?? '', 120);
        $cpf = cpfNumber(inputText($data['cpf'] ?? '', 20, false));
        $sex = customerSex($data['sex'] ?? '', false);
        $email = inputText($data['email'] ?? '', 254, false);
        $phone = phoneNumber(inputText($data['phone'] ?? '', 30, false));
        $external = inputText($data['external_id'] ?? '', 120, false);
        $emailOpt = !empty($data['email_opt_in']) ? 1 : 0;
        $waOpt = !empty($data['wa_opt_in']) ? 1 : 0;
        $referrer = $id === null && !empty($data['referred_by']) ? inputInt($data['referred_by'], 1, PHP_INT_MAX) : null;
        $category = empty($data['category_id']) ? null : inputInt($data['category_id'], 1, PHP_INT_MAX);
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new ValidationException('E-mail inválido.');
        }
        return atomic($this->db, function () use ($name,$cpf,$sex,$email,$phone,$external,$category,$emailOpt,$waOpt,$referrer,$id): int {
            if ($category !== null && !queryOne($this->db, 'SELECT id FROM categories WHERE id=? AND active=1', [$category])) {
                throw new ValidationException('Categoria indisponível.');
            }
            foreach (['cpf' => $cpf, 'external_id' => $external] as $field => $value) {
                if ($value !== '' && queryOne($this->db, "SELECT id FROM customers WHERE $field=? AND id!=?", [$value,$id ?? 0])) {
                    throw new ValidationException('CPF ou identificador do PMS já cadastrado.');
                }
            }
            $values = [$name,$cpf ?: null,$email ?: null,$phone ?: null,$external ?: null,$category,$emailOpt,$waOpt,$sex];
            if ($id !== null) {
                $this->customer($id);
                executeSql($this->db, 'UPDATE customers SET name=?,cpf=?,email=?,phone=?,external_id=?,category_id=?,email_opt_in=?,wa_opt_in=?,sex=COALESCE(?,sex) WHERE id=?', [...$values,$id]);
                auditEvent($this->db, $this->userId, 'customer.update', ['id' => $id]);
                return $id;
            }
            $person = $referrer === null ? null : $this->customer($referrer);
            executeSql($this->db, 'INSERT INTO customers(name,cpf,email,phone,external_id,category_id,email_opt_in,wa_opt_in,sex,referred_by,portal_token,created_at)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?)', [...$values,$referrer,bin2hex(random_bytes(32)),utcNow()]);
            $id = (int) $this->db->lastInsertId();
            $settings = $this->settings();
            if ($person && (int) $settings['referral_cents'] > 0) {
                $this->expireLocked($referrer);
                $bonus = (int) $settings['referral_cents'];
                $ledger = $this->creditLocked($referrer, $bonus, 'Indicação do cliente #' . $id, date('Y-m-d'));
                queueNotification($this->db, 'referral', 'referral:' . $id, $person,
                    notificationVars($settings, $person, $this->available($referrer), ['valor' => brMoney($bonus)]));
                auditEvent($this->db, $this->userId, 'referral.credit', ['ledger_id' => $ledger, 'customer_id' => $id]);
            }
            auditEvent($this->db, $this->userId, 'customer.create', ['id' => $id]);
            return $id;
        });
    }

    public function pmsCustomer(array $data): int
    {
        $external = inputText($data['external_id'] ?? '', 120);
        $row = queryOne($this->db, 'SELECT id FROM customers WHERE external_id=?', [$external]);
        if ($row) {
            return (int) $row['id'];
        }
        $cpf = cpfNumber(inputText($data['cpf'] ?? '', 20, false));
        if ($cpf !== '' && queryOne($this->db, 'SELECT id FROM customers WHERE cpf=?', [$cpf])) {
            throw new ValidationException('CPF já cadastrado. Vincule o identificador do PMS no cadastro existente.');
        }
        return $this->saveCustomer($data);
    }

    public function checkout(int $customer, string $externalId, int $total, string $stayType,
        string $day, ?int $campaign = null, ?string $arrival = null, ?string $reservation = null): array
    {
        $externalId = inputText($externalId, 120);
        $stayType = mb_strtolower(inputText($stayType, 80));
        $day = validDay($day);
        if ($total < 1 || $total > 999999999 || $day > date('Y-m-d')) {
            throw new ValidationException('Valor ou data de checkout inválidos.');
        }
        if ($arrival !== null && (validDay($arrival) > $day)) throw new ValidationException('A entrada deve ser anterior ao checkout.');
        if ($reservation !== null) $reservation = inputText($reservation, 120);
        return atomic($this->db, function () use ($customer,$externalId,$total,$stayType,$day,$campaign,$arrival,$reservation): array {
            if ($reservation !== null) {
                $booking = queryOne($this->db, 'SELECT * FROM reservations WHERE external_id=?', [$reservation]);
                if (!$booking || $booking['status'] === 'cancelled' || (int) $booking['customer_id'] !== $customer) {
                    throw new ValidationException('O cashback pertence ao titular da reserva válida.');
                }
                if ($arrival !== null && $arrival !== $booking['arrival_date']) throw new ValidationException('Entrada divergente da reserva.');
                $arrival = $booking['arrival_date'];
                if ($arrival > $day) throw new ValidationException('A entrada deve ocorrer até o checkout.');
                $linked = queryOne($this->db, 'SELECT id FROM stays WHERE reservation_external_id=?', [$reservation]);
                if ($linked && !queryOne($this->db, 'SELECT id FROM stays WHERE id=? AND external_id=?', [$linked['id'],$externalId])) {
                    throw new ValidationException('Reserva já processada. Envie o valor total da reserva uma única vez.');
                }
            }
            $person = $this->customer($customer);
            $existing = queryOne($this->db, 'SELECT * FROM stays WHERE external_id=?', [$externalId]);
            if ($existing) {
                if ($existing['cancelled']) throw new ValidationException('Estadia cancelada.');
                if ((int) $existing['customer_id'] !== $customer || (int) $existing['total_cents'] !== $total ||
                    $existing['stay_type'] !== $stayType || $existing['checkout_date'] !== $day ||
                    ($existing['campaign_id'] === null ? null : (int) $existing['campaign_id']) !== $campaign ||
                    $existing['reservation_external_id'] !== $reservation ||
                    ($arrival !== null && $existing['arrival_date'] !== $arrival)) {
                    throw new ValidationException('Identificador de estadia já usado com outros dados.');
                }
                return $existing;
            }
            if ($campaign !== null && !queryOne($this->db, 'SELECT id FROM campaigns WHERE id=?', [$campaign])) {
                throw new ValidationException('Campanha não encontrada.');
            }
            $settings = $this->settings();
            if ($arrival !== null) {
                applyNightCategory($this->db, $customer, $arrival, $day);
                $person = $this->customer($customer);
            }
            $accelerator = queryOne($this->db, 'SELECT rate_bps FROM cashback_rules WHERE active=1 AND starts_on IS NOT NULL
                AND starts_on<=? AND ends_on>=? ORDER BY starts_on DESC,id DESC LIMIT 1', [$day,$day]);
            $rule = queryOne($this->db, 'SELECT rate_bps FROM cashback_rules WHERE active=1 AND starts_on IS NULL
                AND (category_id IS NULL OR category_id=?) AND (stay_type IS NULL OR stay_type=?)
                ORDER BY ((category_id IS NOT NULL)+(stay_type IS NOT NULL)) DESC,
                (stay_type IS NOT NULL) DESC,id DESC LIMIT 1', [$person['category_id'],$stayType]);
            $rate = (int) ($accelerator['rate_bps'] ?? $rule['rate_bps'] ?? $settings['rate_bps']);
            $credit = intdiv($total * $rate + 5000, 10000);
            $this->expireLocked($customer);
            $ledger = null;
            if ($credit > 0) {
                $ledger = $this->creditLocked($customer, $credit, 'Checkout ' . $externalId, $day);
            }
            executeSql($this->db, 'INSERT INTO stays(external_id,customer_id,stay_type,total_cents,checkout_date,rate_bps,
                credit_cents,ledger_id,campaign_id,created_at,arrival_date,reservation_external_id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)',
                [$externalId,$customer,$stayType,$total,$day,$rate,$credit,$ledger,$campaign,utcNow(),$arrival,$reservation]);
            $stay = (int) $this->db->lastInsertId();
            awardStayPoints($this->db, $stay, $customer, $total);
            $this->expireLocked($customer);
            $vars = notificationVars($settings, $person, $this->available($customer), [
                'valor' => brMoney($credit), 'estadia' => $externalId, 'stay_id' => $stay
            ]);
            if ($credit > 0) {
                queueNotification($this->db, 'credit', 'credit:' . $stay, $person, $vars);
            }
            $delay = gmdate('Y-m-d H:i:s', time() + (int) $settings['survey_delay_hours'] * 3600);
            queueNotification($this->db, 'survey', 'survey:' . $stay, $person, $vars, $delay);
            auditEvent($this->db, $this->userId, 'stay.checkout', ['stay_id' => $stay]);
            return queryOne($this->db, 'SELECT * FROM stays WHERE id=?', [$stay]);
        });
    }

    public function manualCredit(int $customer, int $cents, string $reason, string $key): int
    {
        $reason = inputText($reason, 120);
        $key = inputText($key, 180);
        if ($cents < 1 || $cents > 999999999) throw new ValidationException('Valor de crédito inválido.');
        return atomic($this->db, function () use ($customer,$cents,$reason,$key): int {
            $person = $this->customer($customer);
            $old = queryOne($this->db, 'SELECT * FROM ledger WHERE request_key=?', [$key]);
            $description = 'Crédito manual: ' . $reason;
            if ($old) {
                if ($old['kind'] !== 'credit' || (int) $old['customer_id'] !== $customer ||
                    (int) $old['cents'] !== $cents || $old['description'] !== $description) {
                    throw new ValidationException('Chave já utilizada com outros dados.');
                }
                return (int) $old['id'];
            }
            $this->expireLocked($customer);
            $id = $this->creditLocked($customer, $cents, $description, date('Y-m-d'), $key);
            queueNotification($this->db, 'credit', 'manual-credit:' . $id, $person,
                notificationVars($this->settings(), $person, $this->available($customer), ['valor' => brMoney($cents)]));
            auditEvent($this->db, $this->userId, 'cashback.manual_credit', ['ledger_id' => $id]);
            return $id;
        });
    }

    public function redeem(int $customer, int $cents, ?int $purchase, string $reference, string $key): int
    {
        $reference = inputText($reference, 120);
        $key = inputText($key, 180);
        if ($cents < 1 || $cents > 999999999 || ($purchase !== null && ($purchase < 1 || $purchase > 999999999 || $cents > $purchase))) {
            throw new ValidationException('Valor de resgate ou compra inválido.');
        }
        return atomic($this->db, function () use ($customer,$cents,$purchase,$reference,$key): int {
            $person = $this->customer($customer);
            $existing = queryOne($this->db, 'SELECT * FROM ledger WHERE request_key=?', [$key]);
            if ($existing) {
                if ($existing['kind'] !== 'redeem' || (int) $existing['customer_id'] !== $customer ||
                    (int) $existing['cents'] !== -$cents || (int) $existing['purchase_cents'] !== ($purchase ?? 0) ||
                    $existing['description'] !== 'Resgate ' . $reference) {
                    throw new ValidationException('Chave já utilizada com outros dados.');
                }
                return (int) $existing['id'];
            }
            $this->expireLocked($customer);
            $balance = $this->available($customer);
            $settings = $this->settings();
            if ($balance < (int) $settings['min_redeem_cents'] || $cents > $balance) {
                throw new ValidationException('Saldo insuficiente ou abaixo do mínimo para resgate.');
            }
            if ((int) $settings['max_redeem_cents'] > 0 && $cents > (int) $settings['max_redeem_cents']) {
                throw new ValidationException('O resgate excede o limite por operação.');
            }
            $limit = (int) $settings['purchase_limit_bps'];
            if ($purchase === null && $limit > 0 && $limit < 10000) {
                throw new ValidationException('A regra percentual exige o valor da compra. Use a integração com esse valor.');
            }
            $cap = $purchase === null ? 0 : intdiv($purchase * $limit, 10000);
            if ($purchase !== null && $limit > 0 && $cents > $cap) {
                throw new ValidationException('O resgate excede o percentual permitido da compra.');
            }
            $id = $this->entry($customer, 'redeem', -$cents, 'Resgate ' . $reference, $key, null, $purchase ?? 0);
            $left = $cents;
            foreach (queryRows($this->db, 'SELECT * FROM lots WHERE customer_id=? AND remaining>0 ORDER BY expires_at,id', [$customer]) as $lot) {
                $take = min($left, (int) $lot['remaining']);
                executeSql($this->db, 'UPDATE lots SET remaining=remaining-? WHERE id=?', [$take,$lot['id']]);
                executeSql($this->db, 'INSERT INTO allocations(debit_id,lot_id,cents) VALUES (?,?,?)', [$id,$lot['id'],$take]);
                $left -= $take;
                if ($left === 0) {
                    break;
                }
            }
            $vars = notificationVars($settings, $person, $balance - $cents, ['valor' => brMoney($cents)]);
            queueNotification($this->db, 'redeem', 'redeem:' . $id, $person, $vars);
            auditEvent($this->db, $this->userId, 'cashback.redeem', ['ledger_id' => $id]);
            return $id;
        });
    }

    public function reverse(int $id): void
    {
        atomic($this->db, function () use ($id): void {
            $entry = queryOne($this->db, 'SELECT * FROM ledger WHERE id=?', [$id])
                ?? throw new ValidationException('Transação não encontrada.');
            if (!in_array($entry['kind'], ['credit','redeem'], true) ||
                queryOne($this->db, 'SELECT id FROM ledger WHERE reversal_of=?', [$id])) {
                throw new ValidationException('Transação não pode ser estornada.');
            }
            $customer = (int) $entry['customer_id'];
            $this->expireLocked($customer);
            if ($entry['kind'] === 'credit') {
                $stay = queryOne($this->db, 'SELECT id FROM stays WHERE ledger_id=?', [$id]);
                if ($stay) {
                    reverseStayPoints($this->db, (int) $stay['id']);
                    executeSql($this->db, 'UPDATE stays SET cancelled=1 WHERE id=?', [$stay['id']]);
                    applyNightCategory($this->db, $customer);
                }
                $lot = queryOne($this->db, 'SELECT * FROM lots WHERE ledger_id=?', [$id]);
                if (!$lot || (int) $lot['remaining'] !== (int) $lot['original']) {
                    throw new ValidationException('Crédito já utilizado ou vencido.');
                }
                executeSql($this->db, 'UPDATE lots SET remaining=0 WHERE id=?', [$lot['id']]);
            } else {
                foreach (queryRows($this->db, 'SELECT a.cents,l.id,l.expires_at FROM allocations a
                    JOIN lots l ON l.id=a.lot_id WHERE a.debit_id=?', [$id]) as $lot) {
                    if ($lot['expires_at'] <= utcNow()) {
                        throw new ValidationException('O crédito utilizado já venceu.');
                    }
                    executeSql($this->db, 'UPDATE lots SET remaining=remaining+? WHERE id=?', [$lot['cents'],$lot['id']]);
                }
            }
            $reversal = $this->entry($customer, 'reversal', -(int) $entry['cents'], 'Estorno da transação #' . $id, null, $id);
            auditEvent($this->db, $this->userId, 'cashback.reverse', ['ledger_id' => $id, 'reversal_id' => $reversal]);
        });
    }

    public function cancelStay(int $id): void
    {
        $stay = queryOne($this->db, 'SELECT * FROM stays WHERE id=?', [$id])
            ?? throw new ValidationException('Estadia não encontrada.');
        if ($stay['cancelled']) throw new ValidationException('Estadia já cancelada.');
        if ($stay['ledger_id'] !== null) {
            $this->reverse((int) $stay['ledger_id']);
            return;
        }
        atomic($this->db, function () use ($id): void {
            if (!executeSql($this->db, 'UPDATE stays SET cancelled=1 WHERE id=? AND cancelled=0', [$id])) {
                throw new ValidationException('Estadia já cancelada.');
            }
            reverseStayPoints($this->db, $id);
            $customer = (int) queryOne($this->db, 'SELECT customer_id FROM stays WHERE id=?', [$id])['customer_id'];
            applyNightCategory($this->db, $customer);
            auditEvent($this->db, $this->userId, 'stay.cancel', ['id' => $id]);
        });
    }

    public function survey(int $customer, int $stay, int $score, string $comment, mixed $answers = [], ?string $version = null): void
    {
        $score = inputInt($score, 0, 10);
        $comment = inputText($comment, 1000, false);
        atomic($this->db, function () use ($customer,$stay,$score,$comment,$answers,$version): void {
            if (!queryOne($this->db, 'SELECT id FROM stays WHERE id=? AND customer_id=? AND cancelled=0', [$stay,$customer]) ||
                queryOne($this->db, 'SELECT id FROM surveys WHERE stay_id=?', [$stay])) {
                throw new ValidationException('Pesquisa indisponível ou já respondida.');
            }
            $settings = queryOne($this->db, 'SELECT survey_questions FROM settings WHERE id=1');
            $questions = surveyQuestions($settings['survey_questions'] ?? null);
            if (($questions || $version !== null) && $version !== surveyQuestionVersion($questions)) {
                throw new ValidationException('A pesquisa foi atualizada. Abra o portal novamente.');
            }
            $snapshot = surveyAnswers($questions, $answers);
            executeSql($this->db, 'INSERT INTO surveys(stay_id,score,comment,created_at,answers_json) VALUES (?,?,?,?,?)',
                [$stay,$score,$comment,utcNow(),json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
        });
    }

    public function draw(string $title, string $start, string $end, int $count, ?int $category): int
    {
        $title = inputText($title, 120);
        $start = validDay($start);
        $end = validDay($end);
        $count = inputInt($count, 1, 100);
        if ($end < $start || $end > date('Y-m-d')) {
            throw new ValidationException('Período do sorteio inválido.');
        }
        return atomic($this->db, function () use ($title,$start,$end,$count,$category): int {
            $sql = 'SELECT DISTINCT c.* FROM customers c JOIN stays s ON s.customer_id=c.id
                WHERE s.cancelled=0 AND s.checkout_date BETWEEN ? AND ? AND (s.ledger_id IS NULL OR NOT EXISTS
                (SELECT 1 FROM ledger r WHERE r.reversal_of=s.ledger_id))';
            $params = [$start,$end];
            if ($category !== null) {
                $sql .= ' AND c.category_id=?';
                $params[] = $category;
            }
            $people = queryRows($this->db, $sql, $params);
            if (count($people) < $count) {
                throw new ValidationException('Não há clientes elegíveis suficientes.');
            }
            for ($i = count($people) - 1; $i > 0; $i--) {
                $j = random_int(0, $i);
                [$people[$i],$people[$j]] = [$people[$j],$people[$i]];
            }
            executeSql($this->db, 'INSERT INTO draws(title,starts_on,ends_on,winner_count,created_at) VALUES (?,?,?,?,?)',
                [$title,$start,$end,$count,utcNow()]);
            $id = (int) $this->db->lastInsertId();
            $settings = $this->settings();
            foreach ($people as $i => $person) {
                $winner = $i < $count ? 1 : 0;
                executeSql($this->db, 'INSERT INTO draw_members(draw_id,customer_id,winner) VALUES (?,?,?)', [$id,$person['id'],$winner]);
                $vars = notificationVars($settings, $person, $this->available((int) $person['id']), [
                    'premio' => $title . ($winner ? ' — você foi contemplado' : ' — participação registrada')
                ]);
                queueNotification($this->db, 'draw', 'draw:' . $id . ':' . $person['id'], $person, $vars);
            }
            auditEvent($this->db, $this->userId, 'draw.run', ['id' => $id, 'winners' => $count]);
            return $id;
        });
    }
}
