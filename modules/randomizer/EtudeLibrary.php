<?php

declare(strict_types=1);

namespace Modules\Randomizer;

use Core\HttpException;
use PDO;

/**
 * The etudes a signed-in account has saved (migrations/004_saved_etudes.sql). An etude is saved from the account's
 * own finished job, so what is stored is always a score EtudeXml wrote. Every read and write is scoped to the
 * account. An account keeps at most MAX.
 */
final class EtudeLibrary
{
    public const MAX = 50;

    /** @var \Closure(): int */
    private \Closure $clock;

    public function __construct(private readonly PDO $db, ?\Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): int => time();
    }

    /**
     * Saves a finished job's etude. Saving the same job again returns the etude already saved.
     *
     * @param array<string,mixed> $result the job's result: sections, bass, treble
     * @return array{id:int, title:string, names:list<string>, created_at:int}
     */
    public function save(int $userId, string $jobId, array $result): array
    {
        $sections = array_values(array_filter($result['sections'] ?? [], 'is_string'));
        $bass = $result['bass'] ?? null;
        $treble = $result['treble'] ?? null;
        if (!is_string($bass) || !is_string($treble) || $sections === []) {
            throw new HttpException(422, 'This etude could not be saved.');
        }

        $existing = $this->findByJob($userId, $jobId);
        if ($existing !== null) {
            return $existing;
        }
        if ($this->count($userId) >= self::MAX) {
            throw new HttpException(409, 'You have ' . self::MAX . ' saved etudes, the most that can be kept. Delete one to save this.');
        }

        $insert = $this->db->prepare('INSERT OR IGNORE INTO saved_etudes (user_id, job_id, title, sections, bass, treble, created_at)
            VALUES (:user, :job, :title, :sections, :bass, :treble, :now)');
        $insert->bindValue(':user', $userId, PDO::PARAM_INT);
        $insert->bindValue(':job', $jobId);
        $insert->bindValue(':title', self::title($sections));
        $insert->bindValue(':sections', json_encode($sections, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $insert->bindValue(':bass', $bass);
        $insert->bindValue(':treble', $treble);
        $insert->bindValue(':now', ($this->clock)(), PDO::PARAM_INT);
        $insert->execute();

        return $this->findByJob($userId, $jobId) ?? throw new HttpException(500, 'This etude could not be saved.');
    }

    /** @return list<array{id:int, title:string, names:list<string>, created_at:int}> newest first */
    public function list(int $userId): array
    {
        $stmt = $this->db->prepare('SELECT id, title, sections, created_at FROM saved_etudes WHERE user_id = :user ORDER BY created_at DESC, id DESC');
        $stmt->bindValue(':user', $userId, PDO::PARAM_INT);
        $stmt->execute();

        return array_map(self::summary(...), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return array{id:int, title:string, names:list<string>, created_at:int, sections:list<string>, bass:string, treble:string}|null */
    public function get(int $id, int $userId): ?array
    {
        $stmt = $this->db->prepare('SELECT id, title, sections, bass, treble, created_at FROM saved_etudes WHERE id = :id AND user_id = :user');
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->bindValue(':user', $userId, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        return self::summary($row) + ['sections' => self::sections($row['sections']), 'bass' => (string) $row['bass'], 'treble' => (string) $row['treble']];
    }

    /** False when the account has no such etude. */
    public function delete(int $id, int $userId): bool
    {
        $stmt = $this->db->prepare('DELETE FROM saved_etudes WHERE id = :id AND user_id = :user');
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->bindValue(':user', $userId, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->rowCount() === 1;
    }

    /** Removes an account's saved etudes (account deletion). */
    public function deleteFor(int $userId): void
    {
        $stmt = $this->db->prepare('DELETE FROM saved_etudes WHERE user_id = :user');
        $stmt->bindValue(':user', $userId, PDO::PARAM_INT);
        $stmt->execute();
    }

    /**
     * The short name of each scale, from the section lines EtudePrompt writes ("C major scale, articulation ...",
     * "D dorian (jazz scale), one octave ...").
     *
     * @param list<string> $sections
     * @return list<string>
     */
    public static function names(array $sections): array
    {
        return array_map(static fn (string $line): string => preg_split('/ scale,| \(jazz scale\)/', $line, 2)[0], $sections);
    }

    /** @param list<string> $sections */
    public static function title(array $sections): string
    {
        $names = self::names($sections);
        $shown = array_slice($names, 0, 3);
        $more = count($names) - count($shown);
        $list = $more > 0
            ? implode(', ', $shown) . " and $more more"
            : (count($shown) > 1 ? implode(', ', array_slice($shown, 0, -1)) . ' and ' . end($shown) : $shown[0]);

        return mb_substr("Etude on $list", 0, 120);
    }

    /** @return array{id:int, title:string, names:list<string>, created_at:int}|null */
    private function findByJob(int $userId, string $jobId): ?array
    {
        $stmt = $this->db->prepare('SELECT id, title, sections, created_at FROM saved_etudes WHERE user_id = :user AND job_id = :job');
        $stmt->bindValue(':user', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':job', $jobId);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : self::summary($row);
    }

    private function count(int $userId): int
    {
        $stmt = $this->db->prepare('SELECT COUNT(*) FROM saved_etudes WHERE user_id = :user');
        $stmt->bindValue(':user', $userId, PDO::PARAM_INT);
        $stmt->execute();

        return (int) $stmt->fetchColumn();
    }

    /**
     * @param array<string,mixed> $row
     * @return array{id:int, title:string, names:list<string>, created_at:int}
     */
    private static function summary(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'title' => (string) $row['title'],
            'names' => self::names(self::sections($row['sections'])),
            'created_at' => (int) $row['created_at'],
        ];
    }

    /** @return list<string> */
    private static function sections(mixed $json): array
    {
        $list = is_string($json) ? json_decode($json, true) : null;

        return is_array($list) ? array_values(array_filter($list, 'is_string')) : [];
    }
}
