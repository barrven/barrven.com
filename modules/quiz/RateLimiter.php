<?php

declare(strict_types=1);

namespace Modules\Quiz;

use PDO;

/**
 * Caps how many LLM calls the quiz makes, because every question costs money.
 *
 *  - per visitor: at most `perClient` requests in any rolling hour
 *  - everyone together: at most `global` requests in any rolling 24 hours
 *
 * A limit of 0 turns that limit off. Requests are stored in SQLite, so the
 * limits hold across PHP processes. Checking and recording happen in one
 * write transaction, so concurrent requests cannot both squeeze under a limit.
 * A request that is let through is recorded even if the provider then fails:
 * the attempt is what costs money and load.
 */
final class RateLimiter
{
    public const CLIENT_WINDOW = 3600;
    public const GLOBAL_WINDOW = 86400;

    /** @var \Closure(): int */
    private \Closure $clock;

    /** @param \Closure|null $clock returns the current Unix time (tests pass a fake) */
    public function __construct(
        private readonly PDO $db,
        private readonly int $perClient,
        private readonly int $global,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): int => time();
    }

    /**
     * Try to spend one request for $client (usually an IP address).
     *
     * @return array{scope:string, retry_after:int}|null null when allowed (and recorded);
     *         otherwise which limit was hit ('client' or 'global') and seconds until a slot frees up
     */
    public function attempt(string $client): ?array
    {
        $now = ($this->clock)();
        $id = hash('sha256', $client);

        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $this->db->prepare('DELETE FROM quiz_requests WHERE created_at <= ?')
                ->execute([$now - self::GLOBAL_WINDOW]);

            $blocked = $this->blocked('client', $this->perClient, self::CLIENT_WINDOW, $now, $id)
                ?? $this->blocked('global', $this->global, self::GLOBAL_WINDOW, $now, null);

            if ($blocked === null) {
                $this->db->prepare('INSERT INTO quiz_requests (client, created_at) VALUES (?, ?)')
                    ->execute([$id, $now]);
            }
            $this->db->exec('COMMIT');

            return $blocked;
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    /** @return array{scope:string, retry_after:int}|null */
    private function blocked(string $scope, int $limit, int $window, int $now, ?string $client): ?array
    {
        if ($limit <= 0) {
            return null;
        }

        $where = 'created_at > ?' . ($client !== null ? ' AND client = ?' : '');
        $args = $client !== null ? [$now - $window, $client] : [$now - $window];

        $count = $this->db->prepare("SELECT COUNT(*) FROM quiz_requests WHERE $where");
        $count->execute($args);
        $used = (int) $count->fetchColumn();
        if ($used < $limit) {
            return null;
        }

        // A slot frees up when enough of the oldest requests age out of the window.
        $oldest = $this->db->prepare(
            "SELECT created_at FROM quiz_requests WHERE $where ORDER BY created_at ASC LIMIT 1 OFFSET " . ($used - $limit)
        );
        $oldest->execute($args);
        $freesAt = (int) $oldest->fetchColumn() + $window;

        return ['scope' => $scope, 'retry_after' => max(1, $freesAt - $now)];
    }

    /** User-facing message for a blocked attempt. */
    public static function message(array $blocked): string
    {
        $minutes = (int) ceil($blocked['retry_after'] / 60);
        $wait = $minutes <= 1 ? 'a minute' : $minutes . ' minutes';
        if ($minutes > 90) {
            $wait = (int) ceil($minutes / 60) . ' hours';
        }

        return $blocked['scope'] === 'client'
            ? "You've reached the hourly limit for generated questions. Try again in about $wait."
            : "The daily limit for generated questions has been reached. Try again in about $wait.";
    }
}
