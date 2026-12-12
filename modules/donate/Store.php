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

    /** Count (and record) a checkout attempt; false when the hourly cap is reached. */
    public function allowAttempt(string $ipHash, int $limitPerHour, int $now): bool
    {
        $this->db->prepare('DELETE FROM donate_requests WHERE created_at < ?')->execute([$now - 3600]);

        $stmt = $this->db->prepare('SELECT COUNT(*) FROM donate_requests WHERE ip_hash = ? AND created_at >= ?');
        $stmt->bindValue(1, $ipHash);
        $stmt->bindValue(2, $now - 3600, PDO::PARAM_INT);
        $stmt->execute();
        if ((int) $stmt->fetchColumn() >= $limitPerHour) {
            return false;
        }

        $this->db->prepare('INSERT INTO donate_requests (ip_hash, created_at) VALUES (?, ?)')->execute([$ipHash, $now]);

        return true;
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
