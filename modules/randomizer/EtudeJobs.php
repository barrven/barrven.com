<?php

declare(strict_types=1);

namespace Modules\Randomizer;

use PDO;

/**
 * The etudes being written or just written, so a page whose request was cut off can still collect its etude
 * (see migrations/003_etude_jobs.sql). A job belongs to one account: every read and write is scoped to it.
 * Jobs are deleted after a day; one still pending after STALE seconds is reported as failed (its PHP request
 * must have died).
 */
final class EtudeJobs
{
    public const ID_PATTERN = '/^[A-Za-z0-9-]{16,64}$/';
    public const STALE = 240;
    private const KEEP = 86400;

    /** @var \Closure(): int */
    private \Closure $clock;

    public function __construct(private readonly PDO $db, ?\Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): int => time();
    }

    public static function validId(mixed $id): bool
    {
        return is_string($id) && preg_match(self::ID_PATTERN, $id) === 1;
    }

    /** Records a new pending job. False when the id is already taken (by this account or another). */
    public function start(string $id, int $userId): bool
    {
        $now = ($this->clock)();
        $old = $this->db->prepare('DELETE FROM etude_jobs WHERE created_at <= :before');
        $old->bindValue(':before', $now - self::KEEP, PDO::PARAM_INT);
        $old->execute();

        $insert = $this->db->prepare('INSERT OR IGNORE INTO etude_jobs (id, user_id, status, created_at) VALUES (:id, :user, \'pending\', :now)');
        $insert->bindValue(':id', $id);
        $insert->bindValue(':user', $userId, PDO::PARAM_INT);
        $insert->bindValue(':now', $now, PDO::PARAM_INT);
        $insert->execute();

        return $insert->rowCount() === 1;
    }

    /** @param array<string,mixed> $result */
    public function finish(string $id, int $userId, array $result): void
    {
        $this->update($id, $userId, 'done', json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), null);
    }

    public function fail(string $id, int $userId, string $message): void
    {
        $this->update($id, $userId, 'failed', null, $message);
    }

    /** @return array{status:string, result:?array<string,mixed>, error:?string}|null null when the account has no such job */
    public function get(string $id, int $userId): ?array
    {
        $stmt = $this->db->prepare('SELECT status, result, error, created_at FROM etude_jobs WHERE id = :id AND user_id = :user');
        $stmt->bindValue(':id', $id);
        $stmt->bindValue(':user', $userId, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        if ($row['status'] === 'pending' && (int) $row['created_at'] <= ($this->clock)() - self::STALE) {
            return ['status' => 'failed', 'result' => null, 'error' => 'The etude took too long to write. Please try again.'];
        }
        $result = is_string($row['result']) ? json_decode($row['result'], true) : null;

        return ['status' => (string) $row['status'], 'result' => is_array($result) ? $result : null, 'error' => $row['error'] === null ? null : (string) $row['error']];
    }

    /** Removes an account's jobs (account deletion). */
    public function deleteFor(int $userId): void
    {
        $stmt = $this->db->prepare('DELETE FROM etude_jobs WHERE user_id = :user');
        $stmt->bindValue(':user', $userId, PDO::PARAM_INT);
        $stmt->execute();
    }

    private function update(string $id, int $userId, string $status, ?string $result, ?string $error): void
    {
        $stmt = $this->db->prepare('UPDATE etude_jobs SET status = :status, result = :result, error = :error WHERE id = :id AND user_id = :user');
        $stmt->bindValue(':status', $status);
        $stmt->bindValue(':result', $result);
        $stmt->bindValue(':error', $error);
        $stmt->bindValue(':id', $id);
        $stmt->bindValue(':user', $userId, PDO::PARAM_INT);
        $stmt->execute();
    }
}
