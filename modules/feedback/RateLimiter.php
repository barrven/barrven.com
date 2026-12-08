<?php

declare(strict_types=1);

namespace Modules\Feedback;

use PDO;

/**
 * The endpoint has no API key, so it is protected by size caps and by this:
 * at most `perClient` submissions per IP in any rolling hour, and `global`
 * across everyone in any rolling 24 hours. A limit of 0 turns it off.
 * A second instance with scope 'key' limits each API key separately. Checking and recording happen in one write transaction. Only a SHA-256 of
 * the IP is stored, and rows older than 24 hours are deleted.
 */
final class RateLimiter
{
    public const CLIENT_WINDOW = 3600;
    public const GLOBAL_WINDOW = 86400;

    /** @var \Closure(): int */
    private \Closure $clock;

    public function __construct(
        private readonly PDO $db,
        private readonly int $perClient,
        private readonly int $global,
        ?\Closure $clock = null,
        private readonly string $scope = 'ip',
    ) {
        $this->clock = $clock ?? static fn (): int => time();
    }

    /** @return array{scope:string, retry_after:int}|null null when allowed (and recorded) */
    public function attempt(string $client): ?array
    {
        $now = ($this->clock)();
        $id = hash('sha256', $client);

        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $this->db->prepare('DELETE FROM feedback_requests WHERE scope = ? AND created_at <= ?')
                ->execute([$this->scope, $now - self::GLOBAL_WINDOW]);

            $blocked = $this->blocked('client', $this->perClient, self::CLIENT_WINDOW, $now, $id)
                ?? $this->blocked('global', $this->global, self::GLOBAL_WINDOW, $now, null);

            if ($blocked === null) {
                $this->db->prepare('INSERT INTO feedback_requests (client, created_at, scope) VALUES (?, ?, ?)')
                    ->execute([$id, $now, $this->scope]);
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

        $where = 'scope = ? AND created_at > ?' . ($client !== null ? ' AND client = ?' : '');
        $args = $client !== null ? [$this->scope, $now - $window, $client] : [$this->scope, $now - $window];

        $count = $this->db->prepare("SELECT COUNT(*) FROM feedback_requests WHERE $where");
        $count->execute($args);
        $used = (int) $count->fetchColumn();
        if ($used < $limit) {
            return null;
        }

        $oldest = $this->db->prepare(
            "SELECT created_at FROM feedback_requests WHERE $where ORDER BY created_at ASC LIMIT 1 OFFSET " . ($used - $limit)
        );
        $oldest->execute($args);

        return ['scope' => $scope, 'retry_after' => max(1, (int) $oldest->fetchColumn() + $window - $now)];
    }
}
