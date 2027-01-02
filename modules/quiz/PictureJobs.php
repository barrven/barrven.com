<?php

declare(strict_types=1);

namespace Modules\Quiz;

use PDO;

/** What is decided so far about each lesson's automatic pictures, which ones were turned down, and the daily limits (decisions.md D32). */
final class PictureJobs
{
    /** @var \Closure(): int */
    private \Closure $clock;

    public function __construct(private readonly PDO $db, ?\Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): int => time();
    }

    /** The plan kept for this text, or [] when there is none or the text has changed since. @return array<string,mixed> */
    public function plan(int $courseId, string $lesson, string $hash): array
    {
        $plan = $this->run('SELECT plan FROM picture_jobs WHERE course_id = :course AND lesson = :lesson AND content_hash = :hash AND done_at IS NULL',
            ['course' => $courseId, 'lesson' => $lesson, 'hash' => $hash])->fetchColumn();

        return is_string($plan) ? (array) json_decode($plan, true) : [];
    }

    /** @param array<string,mixed> $plan */
    public function savePlan(int $courseId, string $lesson, string $hash, array $plan): void
    {
        $this->run('INSERT INTO picture_jobs (course_id, lesson, content_hash, plan) VALUES (:course, :lesson, :hash, :plan)
            ON CONFLICT (course_id, lesson) DO UPDATE SET content_hash = excluded.content_hash, plan = excluded.plan, done_at = NULL',
            ['course' => $courseId, 'lesson' => $lesson, 'hash' => $hash, 'plan' => json_encode($plan, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)]);
    }

    public function finish(int $courseId, string $lesson): void
    {
        $this->run('UPDATE picture_jobs SET plan = NULL, done_at = :now WHERE course_id = :course AND lesson = :lesson',
            ['now' => ($this->clock)(), 'course' => $courseId, 'lesson' => $lesson]);
    }

    /** The slugs of the lessons already looked at. @return list<string> */
    public function done(int $courseId): array
    {
        return array_map('strval', $this->run('SELECT lesson FROM picture_jobs WHERE course_id = :course AND done_at IS NOT NULL',
            ['course' => $courseId])->fetchAll(PDO::FETCH_COLUMN));
    }

    /** Commons page ids not to add to the course: turned down by the owner, or there already. @return list<int> */
    public function unwanted(int $courseId): array
    {
        return array_map('intval', $this->run('SELECT page_id FROM picture_rejects WHERE course_id = :course
            UNION SELECT page_id FROM lesson_images WHERE course_id = :course2 AND page_id IS NOT NULL',
            ['course' => $courseId, 'course2' => $courseId])->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Count one lesson looked at, or one search by hand, against the daily limits (0 is off).
     *
     * @param 'lesson'|'search' $kind
     * @return string|null null when allowed, else what to tell the user
     */
    public function reserve(int $userId, string $kind, int $perAccount, int $global): ?string
    {
        $now = ($this->clock)();
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $this->run('DELETE FROM picture_calls WHERE created_at <= :before', ['before' => $now - 86400]);
            $used = $this->run('SELECT COUNT(*) AS n, COALESCE(SUM(user_id = :user), 0) AS mine FROM picture_calls WHERE kind = :kind',
                ['user' => $userId, 'kind' => $kind])->fetch(PDO::FETCH_ASSOC);
            $what = $kind === 'lesson' ? 'lessons looked at for pictures' : 'picture searches';
            $blocked = match (true) {
                $perAccount > 0 && (int) $used['mine'] >= $perAccount => "You've used today's limit of $perAccount $what. Carry on tomorrow.",
                $global > 0 && (int) $used['n'] >= $global => "The site has reached today's limit of $what. Carry on tomorrow.",
                default => null,
            };
            if ($blocked === null) {
                $this->run('INSERT INTO picture_calls (user_id, kind, created_at) VALUES (:user, :kind, :now)', ['user' => $userId, 'kind' => $kind, 'now' => $now]);
            }
            $this->db->exec('COMMIT');

            return $blocked;
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    /** Account deletion; the rest goes with the account's courses. */
    public function deleteFor(int $userId): void
    {
        $this->run('DELETE FROM picture_calls WHERE user_id = :user', ['user' => $userId]);
    }

    /** @param array<string,int|string> $params */
    private function run(string $sql, array $params): \PDOStatement
    {
        $stmt = $this->db->prepare($sql);
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->execute();

        return $stmt;
    }
}
