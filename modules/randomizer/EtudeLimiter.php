<?php

declare(strict_types=1);

namespace Modules\Randomizer;

use PDO;

/**
 * Caps how many etudes are written, because each one is a paid LLM call:
 *   - per account: at most `perAccount` in any rolling hour (ETUDE_LIMIT_PER_HOUR, default 5)
 *   - everyone together: at most `global` in any rolling 24 hours (ETUDE_LIMIT_PER_DAY, default 100)
 * A limit of 0 turns that limit off. Checking and recording happen in one write transaction, so two requests
 * at once can't both squeeze under a limit, and an attempt that is let through counts even if the model then
 * fails: the attempt is what costs money. Rows older than a day are deleted.
 */
final class EtudeLimiter
{
    public const ACCOUNT_WINDOW = 3600;
    public const GLOBAL_WINDOW = 86400;

    /** @var \Closure(): int */
    private \Closure $clock;

    public function __construct(
        private readonly PDO $db,
        private readonly int $perAccount,
        private readonly int $global,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): int => time();
    }

    /** @return array{scope:string, retry_after:int}|null null when allowed (and recorded) */
    public function attempt(int $userId): ?array
    {
        $now = ($this->clock)();
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $delete = $this->db->prepare('DELETE FROM etude_requests WHERE created_at <= :before');
            $delete->bindValue(':before', $now - self::GLOBAL_WINDOW, PDO::PARAM_INT);
            $delete->execute();

            $blocked = $this->blocked('account', $this->perAccount, self::ACCOUNT_WINDOW, $now, $userId)
                ?? $this->blocked('global', $this->global, self::GLOBAL_WINDOW, $now, null);

            if ($blocked === null) {
                $insert = $this->db->prepare('INSERT INTO etude_requests (user_id, created_at) VALUES (:user, :now)');
                $insert->bindValue(':user', $userId, PDO::PARAM_INT);
                $insert->bindValue(':now', $now, PDO::PARAM_INT);
                $insert->execute();
            }
            $this->db->exec('COMMIT');

            return $blocked;
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    /** Removes an account's rows (account deletion). */
    public function deleteFor(int $userId): void
    {
        $stmt = $this->db->prepare('DELETE FROM etude_requests WHERE user_id = :id');
        $stmt->bindValue(':id', $userId, PDO::PARAM_INT);
        $stmt->execute();
    }

    /** @return array{scope:string, retry_after:int}|null */
    private function blocked(string $scope, int $limit, int $window, int $now, ?int $userId): ?array
    {
        if ($limit <= 0) {
            return null;
        }
        $where = 'created_at > :since' . ($userId !== null ? ' AND user_id = :user' : '');
        $bind = function (\PDOStatement $stmt) use ($now, $window, $userId): void {
            $stmt->bindValue(':since', $now - $window, PDO::PARAM_INT);
            if ($userId !== null) {
                $stmt->bindValue(':user', $userId, PDO::PARAM_INT);
            }
        };

        $count = $this->db->prepare("SELECT COUNT(*) FROM etude_requests WHERE $where");
        $bind($count);
        $count->execute();
        $used = (int) $count->fetchColumn();
        if ($used < $limit) {
            return null;
        }

        // A slot frees up when enough of the oldest requests age out of the window
        $oldest = $this->db->prepare("SELECT created_at FROM etude_requests WHERE $where ORDER BY created_at ASC LIMIT 1 OFFSET :skip");
        $bind($oldest);
        $oldest->bindValue(':skip', $used - $limit, PDO::PARAM_INT);
        $oldest->execute();
        $freesAt = (int) $oldest->fetchColumn() + $window;

        return ['scope' => $scope, 'retry_after' => max(1, $freesAt - $now)];
    }

    /** @param array{scope:string, retry_after:int} $blocked */
    public static function message(array $blocked): string
    {
        $minutes = (int) ceil($blocked['retry_after'] / 60);
        $wait = $minutes <= 1 ? 'a minute' : ($minutes > 90 ? (int) ceil($minutes / 60) . ' hours' : $minutes . ' minutes');

        return $blocked['scope'] === 'account'
            ? "You've written as many etudes as you can this hour. Try again in about $wait."
            : "The site has written as many etudes as it can today. Try again in about $wait.";
    }
}
