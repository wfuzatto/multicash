<?php
declare(strict_types=1);

require_once __DIR__ . '/loyalty.php';
require_once __DIR__ . '/engagement.php';

function queueScheduled(PDO $db): void
{
    (new Loyalty($db))->expire();
    if (!tenantAllows('relationship')) return;
    atomic($db, function () use ($db): void {
        $settings = queryOne($db, 'SELECT * FROM settings WHERE id=1');
        if (tenantAllows('pms')) queuePrearrivals($db, $settings);
        $cutoff = (new DateTimeImmutable('today'))->modify('-' . (int) $settings['inactive_days'] . ' days')->format('Y-m-d');
        if (queryOne($db, "SELECT event FROM notification_templates WHERE event='reactivation' AND enabled=1")) {
            $people = queryRows($db, 'SELECT c.*,MAX(s.id) AS last_id,MAX(s.checkout_date) AS last_day
                FROM customers c JOIN stays s ON s.customer_id=c.id
                WHERE s.cancelled=0 AND (s.ledger_id IS NULL OR NOT EXISTS (SELECT 1 FROM ledger r WHERE r.reversal_of=s.ledger_id))
                GROUP BY c.id HAVING MAX(s.checkout_date)<=?', [$cutoff]);
            foreach ($people as $person) {
                $balance = (int) queryOne($db, 'SELECT COALESCE(SUM(remaining),0) AS n FROM lots WHERE customer_id=?', [$person['id']])['n'];
                queueNotification($db, 'reactivation', 'reactivation:' . $person['id'] . ':' . $person['last_day'],
                    $person, notificationVars($settings, $person, $balance));
            }
        }
        $campaigns = tenantAllows('advanced') ?
            queryRows($db, "SELECT * FROM campaigns WHERE status='scheduled' AND scheduled_at<=? ORDER BY id", [utcNow()]) : [];
        foreach ($campaigns as $campaign) {
            $sql = 'SELECT c.*,COALESCE((SELECT SUM(remaining) FROM lots WHERE customer_id=c.id),0) AS balance FROM customers c';
            $params = [];
            if ($campaign['category_id'] !== null) {
                $sql .= ' WHERE c.category_id=?';
                $params[] = $campaign['category_id'];
            }
            foreach (queryRows($db, $sql, $params) as $person) {
                queueNotification($db, 'campaign', 'campaign:' . $campaign['id'] . ':' . $person['id'], $person,
                    notificationVars($settings, $person, (int) $person['balance'], ['mensagem' => $campaign['message']]));
            }
            executeSql($db, "UPDATE campaigns SET status='queued' WHERE id=?", [$campaign['id']]);
            auditEvent($db, null, 'campaign.queue', ['id' => (int) $campaign['id']]);
        }
    });
}

function processOutbox(PDO $db, int $limit = 50, ?callable $sender = null): array
{
    $counts = ['sent' => 0, 'failed' => 0];
    for ($i = 0; $i < $limit; $i++) {
        $job = atomic($db, function () use ($db): ?array {
            $now = utcNow();
            executeSql($db, "UPDATE outbox SET status='failed',last_error='Tentativas esgotadas.'
                WHERE status='processing' AND lease_until<=? AND attempts>=5", [$now]);
            $row = queryOne($db, "SELECT * FROM outbox WHERE
                (status='pending' AND available_at<=? OR status='processing' AND lease_until<=?)
                AND attempts<5 ORDER BY id LIMIT 1", [$now,$now]);
            if (!$row) {
                return null;
            }
            executeSql($db, "UPDATE outbox SET status='processing',attempts=attempts+1,lease_until=? WHERE id=?",
                [gmdate('Y-m-d H:i:s', time() + 300),$row['id']]);
            $row['attempts'] = (int) $row['attempts'] + 1;
            return $row;
        });
        if (!$job) {
            break;
        }
        try {
            $payload = json_decode($job['payload'], true, 512, JSON_THROW_ON_ERROR);
            if (!tenantNoticeAllowed((string) ($payload['event'] ?? ''))) {
                executeSql($db, "UPDATE outbox SET status='skipped',lease_until=NULL,last_error='Recurso indisponível no plano.' WHERE id=?", [$job['id']]);
                continue;
            }
            $settings = queryOne($db, 'SELECT * FROM settings WHERE id=1');
            if (($payload['event'] ?? '') === 'prearrival') {
                $reservation = queryOne($db, 'SELECT * FROM reservations WHERE id=?', [$payload['reservation_id'] ?? 0]);
                if (!$reservation || $reservation['status'] !== 'confirmed' ||
                    (int) $reservation['revision'] !== (int) ($payload['reservation_revision'] ?? 0) ||
                    (int) $reservation['customer_id'] !== (int) $job['customer_id'] || $reservation['arrival_date'] < date('Y-m-d')) {
                    executeSql($db, "UPDATE outbox SET status='skipped',lease_until=NULL,last_error='Reserva indisponível.' WHERE id=?", [$job['id']]);
                    continue;
                }
            }
            $customer = queryOne($db, 'SELECT email,phone,email_opt_in,wa_opt_in FROM customers WHERE id=?', [$job['customer_id']]);
            if (!$customer || !(int) $customer[$job['channel'] === 'email' ? 'email_opt_in' : 'wa_opt_in']) {
                executeSql($db, "UPDATE outbox SET status='skipped',lease_until=NULL,last_error=? WHERE id=?",
                    ['Autorização removida antes do envio.', $job['id']]);
                continue;
            }
            if (($payload['event'] ?? '') === 'prearrival' &&
                $job['recipient'] !== ($customer[$job['channel'] === 'email' ? 'email' : 'phone'] ?? '')) {
                executeSql($db, "UPDATE outbox SET status='skipped',lease_until=NULL,last_error='Contato alterado.' WHERE id=?", [$job['id']]);
                continue;
            }
            $enabled = queryOne($db, 'SELECT enabled FROM notification_templates WHERE event=? AND channel=?',
                [$payload['event'],$job['channel']]);
            if (!$enabled || !(int) $enabled['enabled']) {
                throw new RuntimeException('Canal desativado para esta notificação.');
            }
            if ($sender !== null) {
                $sender($settings, $job, $payload);
            } elseif ($job['channel'] === 'email') {
                sendEmail($settings, $job['recipient'], $payload);
            } else {
                sendWhatsApp($settings, $job['recipient'], $payload);
            }
            executeSql($db, "UPDATE outbox SET status='sent',sent_at=?,lease_until=NULL,last_error=NULL WHERE id=?",
                [utcNow(),$job['id']]);
            $counts['sent']++;
        } catch (Throwable $e) {
            $message = $e instanceof RuntimeException ? $e->getMessage() : 'Falha no envio.';
            $status = (int) $job['attempts'] >= 5 ? 'failed' : 'pending';
            $next = gmdate('Y-m-d H:i:s', time() + min(3600, 60 * (2 ** ((int) $job['attempts'] - 1))));
            executeSql($db, 'UPDATE outbox SET status=?,available_at=?,lease_until=NULL,last_error=? WHERE id=?',
                [$status,$next,mb_substr($message, 0, 200),$job['id']]);
            $counts['failed']++;
        }
    }
    return $counts;
}
