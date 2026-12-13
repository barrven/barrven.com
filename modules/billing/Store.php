<?php

declare(strict_types=1);

namespace Modules\Billing;

use Core\Db;
use PDO;

/** billing.sqlite: Stripe customers, subscriptions and the webhook events already applied. */
final class Store
{
    /** Statuses in which the account has the plan. past_due keeps it: Stripe is still retrying the payment. */
    public const ENTITLED = ['active', 'trialing', 'past_due'];

    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Db::module('billing');
    }

    // ---- Customers ----

    public function customerFor(int $userId): ?string
    {
        $stmt = $this->db->prepare('SELECT stripe_customer_id FROM customers WHERE user_id = ?');
        $stmt->bindValue(1, $userId, PDO::PARAM_INT);
        $stmt->execute();
        $id = $stmt->fetchColumn();

        return $id === false ? null : (string) $id;
    }

    public function userForCustomer(string $customerId): ?int
    {
        $stmt = $this->db->prepare('SELECT user_id FROM customers WHERE stripe_customer_id = ?');
        $stmt->execute([$customerId]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    /** Remembers which Stripe customer is this account's. An account has at most one. */
    public function linkCustomer(int $userId, string $customerId): void
    {
        $stmt = $this->db->prepare('INSERT OR IGNORE INTO customers (user_id, stripe_customer_id, created_at) VALUES (?, ?, ?)');
        $stmt->bindValue(1, $userId, PDO::PARAM_INT);
        $stmt->bindValue(2, $customerId);
        $stmt->bindValue(3, time(), PDO::PARAM_INT);
        $stmt->execute();
    }

    // ---- Subscriptions ----

    /**
     * Records a subscription as Stripe describes it, unless we already hold a newer picture of it.
     * Returns false when the event was older than what we have (events can arrive out of order).
     *
     * @param array{user_id:int,status:string,plan:string,price_id:string,current_period_end:?int,cancel_at_period_end:bool} $sub
     */
    public function saveSubscription(string $subscriptionId, array $sub, int $eventAt): bool
    {
        $stmt = $this->db->prepare(
            'INSERT INTO subscriptions (stripe_subscription_id, user_id, status, plan, price_id, current_period_end, cancel_at_period_end, event_at, updated_at)
             VALUES (:id, :user, :status, :plan, :price, :end, :cancel, :at, :now)
             ON CONFLICT(stripe_subscription_id) DO UPDATE SET
                 user_id = excluded.user_id, status = excluded.status, plan = excluded.plan, price_id = excluded.price_id,
                 current_period_end = excluded.current_period_end, cancel_at_period_end = excluded.cancel_at_period_end,
                 event_at = excluded.event_at, updated_at = excluded.updated_at
             WHERE excluded.event_at >= subscriptions.event_at'
        );
        $stmt->bindValue(':id', $subscriptionId);
        $stmt->bindValue(':user', $sub['user_id'], PDO::PARAM_INT);
        $stmt->bindValue(':status', $sub['status']);
        $stmt->bindValue(':plan', $sub['plan']);
        $stmt->bindValue(':price', $sub['price_id']);
        $stmt->bindValue(':end', $sub['current_period_end'], $sub['current_period_end'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':cancel', $sub['cancel_at_period_end'] ? 1 : 0, PDO::PARAM_INT);
        $stmt->bindValue(':at', $eventAt, PDO::PARAM_INT);
        $stmt->bindValue(':now', time(), PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->rowCount() === 1;
    }

    /**
     * The account's current subscription: an entitled one if there is one (the newest), else null.
     *
     * @return array{stripe_subscription_id:string,status:string,plan:string,current_period_end:?int,cancel_at_period_end:bool}|null
     */
    public function activeFor(int $userId): ?array
    {
        $marks = implode(',', array_fill(0, count(self::ENTITLED), '?'));
        $stmt = $this->db->prepare(
            "SELECT stripe_subscription_id, status, plan, current_period_end, cancel_at_period_end
             FROM subscriptions WHERE user_id = ? AND status IN ($marks) ORDER BY event_at DESC, rowid DESC LIMIT 1"
        );
        $stmt->bindValue(1, $userId, PDO::PARAM_INT);
        foreach (self::ENTITLED as $i => $status) {
            $stmt->bindValue($i + 2, $status);
        }
        $stmt->execute();
        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }

        return [
            'stripe_subscription_id' => (string) $row['stripe_subscription_id'],
            'status' => (string) $row['status'],
            'plan' => (string) $row['plan'],
            'current_period_end' => $row['current_period_end'] === null ? null : (int) $row['current_period_end'],
            'cancel_at_period_end' => (int) $row['cancel_at_period_end'] === 1,
        ];
    }

    // ---- Webhook events ----

    /** Marks the event as applied. False when it already was. */
    public function recordEvent(string $eventId): bool
    {
        $stmt = $this->db->prepare('INSERT OR IGNORE INTO events (event_id, received_at) VALUES (?, ?)');
        $stmt->bindValue(1, $eventId);
        $stmt->bindValue(2, time(), PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->rowCount() === 1;
    }

    public function transaction(callable $work): mixed
    {
        $this->db->beginTransaction();
        try {
            $result = $work();
            $this->db->commit();

            return $result;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** Account deletion: the account's own rows go. Stripe keeps its records. */
    public function deleteFor(int $userId): void
    {
        foreach (['DELETE FROM subscriptions WHERE user_id = ?', 'DELETE FROM customers WHERE user_id = ?'] as $sql) {
            $stmt = $this->db->prepare($sql);
            $stmt->bindValue(1, $userId, PDO::PARAM_INT);
            $stmt->execute();
        }
    }
}
