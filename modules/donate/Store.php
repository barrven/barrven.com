<?php

declare(strict_types=1);

namespace Modules\Donate;

use Core\Db;
use PDO;

/** Donation rows, processed webhook events and the checkout rate-limit counter. */
final class Store
{
    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Db::module('donate');
    }

    public function db(): PDO
    {
        return $this->db;
    }

    /** @return array<string, mixed>|null */
    public function byRequestKey(string $key): ?array
    {
        return $this->one('SELECT * FROM donations WHERE request_key = ?', [$key]);
    }

    /** @return array<string, mixed>|null */
    public function byToken(string $token): ?array
    {
        return $this->one('SELECT * FROM donations WHERE token = ?', [$token]);
    }

    /** @return array<string, mixed>|null */
    public function bySession(string $sessionId): ?array
    {
        return $this->one('SELECT * FROM donations WHERE session_id = ?', [$sessionId]);
    }

    /** @return array<string, mixed> */
    public function create(string $token, string $requestKey, string $mode, int $amount, string $currency, int $now): array
    {
        $this->db->prepare(
            'INSERT INTO donations (token, request_key, mode, amount, currency, status, created_at)
             VALUES (?, ?, ?, ?, ?, \'pending\', ?)'
        )->execute([$token, $requestKey, $mode, $amount, $currency, $now]);

        return $this->byToken($token) ?? throw new \RuntimeException('Donation row missing after insert.');
    }

    public function attachSession(int $id, string $sessionId, string $url): void
    {
        $this->db->prepare('UPDATE donations SET session_id = ?, checkout_url = ? WHERE id = ?')
            ->execute([$sessionId, $url, $id]);
    }

    public const STATUSES = ['pending', 'completed', 'expired', 'failed'];
    public const MODES = ['payment', 'subscription'];

    /**
     * Newest first, for the admin page. Unknown filter values are ignored.
     *
     * @return list<array<string, mixed>>
     */
    public function list(string $status = '', string $mode = '', int $limit = 200): array
    {
        [$where, $args] = $this->filter($status, $mode);
        $stmt = $this->db->prepare('SELECT * FROM donations' . $where . ' ORDER BY created_at DESC, id DESC LIMIT ' . max(1, $limit));
        $stmt->execute($args);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function count(string $status = '', string $mode = ''): int
    {
        [$where, $args] = $this->filter($status, $mode);
        $stmt = $this->db->prepare('SELECT COUNT(*) FROM donations' . $where);
        $stmt->execute($args);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Totals for the admin page. Money is only added up within one currency,
     * so each currency gets its own row.
     *
     * @return array{
     *     received: list<array{currency: string, gifts: int, total: int}>,
     *     monthly: list<array{currency: string, gifts: int, total: int}>,
     *     byStatus: array<string, int>
     * }
     */
    public function summary(): array
    {
        $received = $this->db->query(
            'SELECT currency, COUNT(*) AS gifts, SUM(amount) AS total
               FROM donations WHERE status = \'completed\' GROUP BY currency ORDER BY currency'
        )->fetchAll(PDO::FETCH_ASSOC);

        // A monthly gift still counts while Stripe says it is active (or in a free trial).
        $monthly = $this->db->query(
            'SELECT currency, COUNT(*) AS gifts, SUM(amount) AS total
               FROM donations
              WHERE status = \'completed\' AND mode = \'subscription\' AND subscription_status IN (\'active\', \'trialing\')
              GROUP BY currency ORDER BY currency'
        )->fetchAll(PDO::FETCH_ASSOC);

        $byStatus = array_fill_keys(self::STATUSES, 0);
        foreach ($this->db->query('SELECT status, COUNT(*) AS n FROM donations GROUP BY status')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $byStatus[(string) $row['status']] = (int) $row['n'];
        }

        $cast = static fn (array $r): array => ['currency' => (string) $r['currency'], 'gifts' => (int) $r['gifts'], 'total' => (int) $r['total']];

        return ['received' => array_map($cast, $received), 'monthly' => array_map($cast, $monthly), 'byStatus' => $byStatus];
    }

    /** @return array{0: string, 1: list<string>} */
    private function filter(string $status, string $mode): array
    {
        $where = [];
        $args = [];
        if (in_array($status, self::STATUSES, true)) {
            $where[] = 'status = ?';
            $args[] = $status;
        }
        if (in_array($mode, self::MODES, true)) {
            $where[] = 'mode = ?';
            $args[] = $mode;
        }

        return [$where === [] ? '' : ' WHERE ' . implode(' AND ', $where), $args];
    }

    /** Attach a session id found through the webhook's reference, only if none is stored yet. */
    public function attachSessionIfMissing(int $id, string $sessionId): void
    {
        $this->db->prepare('UPDATE donations SET session_id = ? WHERE id = ? AND session_id IS NULL')
            ->execute([$sessionId, $id]);
    }

    /**
     * Move a donation to a new status. Compare-and-set: only a pending donation
     * can change, so an older event can never undo a final state.
     */
    public function transition(int $id, string $to, ?string $subscriptionId, ?int $now): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE donations
                SET status = :to,
                    subscription_id = COALESCE(:sub, subscription_id),
                    completed_at = CASE WHEN :to = \'completed\' THEN :now ELSE completed_at END
              WHERE id = :id AND status = \'pending\''
        );
        $stmt->bindValue(':to', $to);
        $stmt->bindValue(':sub', $subscriptionId);
        $stmt->bindValue(':now', $now, PDO::PARAM_INT);
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->rowCount() === 1;
    }

    public function setSubscriptionStatus(string $subscriptionId, string $status): void
    {
        $this->db->prepare('UPDATE donations SET subscription_status = ? WHERE subscription_id = ?')
            ->execute([$status, $subscriptionId]);
    }

    /** True when this event id was not seen before (and is now recorded). */
    public function claimEvent(string $eventId, string $type, int $now): bool
    {
        $stmt = $this->db->prepare('INSERT OR IGNORE INTO webhook_events (event_id, type, processed_at) VALUES (?, ?, ?)');
        $stmt->execute([$eventId, $type, $now]);

        return $stmt->rowCount() === 1;
    }

    /**
     * Count (and record) a checkout attempt; false when the hourly cap is reached. Checked and
     * recorded in one write transaction, so parallel checkouts can't all slip under the cap.
     */
    public function allowAttempt(string $ipHash, int $limitPerHour, int $now): bool
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $purge = $this->db->prepare('DELETE FROM donate_requests WHERE created_at < ?');
            $purge->bindValue(1, $now - 3600, PDO::PARAM_INT);
            $purge->execute();

            $stmt = $this->db->prepare('SELECT COUNT(*) FROM donate_requests WHERE ip_hash = ? AND created_at >= ?');
            $stmt->bindValue(1, $ipHash);
            $stmt->bindValue(2, $now - 3600, PDO::PARAM_INT);
            $stmt->execute();
            if ((int) $stmt->fetchColumn() >= $limitPerHour) {
                $this->db->exec('COMMIT');
                return false;
            }

            $insert = $this->db->prepare('INSERT INTO donate_requests (ip_hash, created_at) VALUES (?, ?)');
            $insert->bindValue(1, $ipHash);
            $insert->bindValue(2, $now, PDO::PARAM_INT);
            $insert->execute();
            $this->db->exec('COMMIT');

            return true;
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    /**
     * @param array<int, mixed> $params
     * @return array<string, mixed>|null
     */
    private function one(string $sql, array $params): ?array
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch();

        return is_array($row) ? $row : null;
    }
}
