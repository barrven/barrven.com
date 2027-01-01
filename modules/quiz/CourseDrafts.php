<?php

declare(strict_types=1);

namespace Modules\Quiz;

use PDO;

/**
 * Courses being written by the model (decisions.md D29), and the daily limits on writing.
 * Every read and write is scoped to the owning account.
 *
 * `started_at` is a lock: one model call at a time per draft. It lapses after STALE seconds,
 * in case the PHP request died.
 */
final class CourseDrafts
{
    public const MAX_DRAFTS = 3;
    /** Longer than the longest model call (WRITE_TIMEOUT). */
    public const STALE = 120;
    public const WRITE_TIMEOUT = 85;   // under Cloudflare's 100 s
    public const KEEP = 30 * 86400;

    /** @var \Closure(): int */
    private \Closure $clock;

    public function __construct(private readonly PDO $db, ?\Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): int => time();
    }

    /** A new draft's id. Drafts nobody has touched for KEEP seconds are deleted first. Null when the account has MAX_DRAFTS. */
    public function create(int $userId, string $topic, string $level, string $size): ?int
    {
        $now = ($this->clock)();
        $this->run('DELETE FROM course_drafts WHERE updated_at <= :before', ['before' => $now - self::KEEP]);
        $made = $this->run(
            'INSERT INTO course_drafts (user_id, topic, level, size, created_at, updated_at)
             SELECT :user, :topic, :level, :size, :now, :now2 WHERE (SELECT COUNT(*) FROM course_drafts WHERE user_id = :owner) < :max',
            ['user' => $userId, 'topic' => $topic, 'level' => $level, 'size' => $size, 'now' => $now, 'now2' => $now, 'owner' => $userId, 'max' => self::MAX_DRAFTS],
        );

        return $made === 1 ? (int) $this->db->lastInsertId() : null;
    }

    /** @return list<array{id:int,topic:string,title:string,lessons:int,written:int}> newest first */
    public function ownedBy(int $userId): array
    {
        return array_map(static fn (array $r): array => [
            'id' => (int) $r['draft_id'],
            'topic' => (string) $r['topic'],
            'title' => (string) $r['title'],
            'lessons' => (int) $r['lessons'],
            'written' => (int) $r['written'],
        ], $this->all(
            'SELECT d.draft_id, d.topic, d.title, COUNT(l.position) AS lessons, COUNT(l.content) AS written
             FROM course_drafts d LEFT JOIN draft_lessons l ON l.draft_id = d.draft_id
             WHERE d.user_id = :user GROUP BY d.draft_id ORDER BY d.updated_at DESC, d.draft_id DESC',
            ['user' => $userId],
        ));
    }

    /**
     * @return array{id:int,topic:string,level:string,size:string,title:string,description:string,planning:bool,elapsed:int,error:?string,
     *     sections:?list<array{title:string,lessons:list<array{title:string,covers:string}>}>,
     *     lessons:list<array{position:int,section:string,section_no:int,title:string,covers:string,content:?string,writing:bool,elapsed:int,error:?string}>}|null
     */
    public function get(int $userId, int $id): ?array
    {
        $row = $this->all('SELECT * FROM course_drafts WHERE draft_id = :id AND user_id = :user', ['id' => $id, 'user' => $userId])[0] ?? null;
        if ($row === null) {
            return null;
        }
        $now = ($this->clock)();
        $fresh = $now - self::STALE;
        // Seconds the model call has been running, for the progress bar.
        $elapsed = static fn (mixed $started): int => $started === null ? 0 : max(0, $now - (int) $started);

        return [
            'id' => $id,
            'topic' => (string) $row['topic'],
            'level' => (string) $row['level'],
            'size' => (string) $row['size'],
            'title' => (string) $row['title'],
            'description' => (string) $row['description'],
            'planning' => $row['started_at'] !== null && (int) $row['started_at'] > $fresh,
            'elapsed' => $elapsed($row['started_at']),
            'error' => $row['error'] === null ? null : (string) $row['error'],
            'sections' => $row['outline'] === null ? null : json_decode((string) $row['outline'], true, 32, JSON_THROW_ON_ERROR),
            'lessons' => array_map(static fn (array $l): array => [
                'position' => (int) $l['position'],
                'section' => (string) $l['section'],
                'section_no' => (int) $l['section_no'],
                'title' => (string) $l['title'],
                'covers' => (string) $l['covers'],
                'content' => $l['content'] === null ? null : (string) $l['content'],
                'writing' => $l['started_at'] !== null && (int) $l['started_at'] > $fresh,
                'elapsed' => $elapsed($l['started_at']),
                'error' => $l['error'] === null ? null : (string) $l['error'],
            ], $this->all('SELECT * FROM draft_lessons WHERE draft_id = :id ORDER BY position', ['id' => $id])),
        ];
    }

    /** Take the lock for planning. False when it is taken, or there is already an outline. */
    public function claimOutline(int $userId, int $id): bool
    {
        $now = ($this->clock)();

        return $this->run(
            'UPDATE course_drafts SET started_at = :now, error = NULL, updated_at = :now2
             WHERE draft_id = :id AND user_id = :user AND outline IS NULL AND (started_at IS NULL OR started_at <= :stale)',
            ['now' => $now, 'now2' => $now, 'id' => $id, 'user' => $userId, 'stale' => $now - self::STALE],
        ) === 1;
    }

    /** @param array{title:string,description:string,sections:list<array<string,mixed>>} $outline */
    public function saveOutline(int $userId, int $id, array $outline): void
    {
        $this->run(
            'UPDATE course_drafts SET title = :title, description = :description, outline = :outline, started_at = NULL, error = NULL, updated_at = :now
             WHERE draft_id = :id AND user_id = :user',
            ['title' => $outline['title'], 'description' => $outline['description'], 'now' => ($this->clock)(), 'id' => $id, 'user' => $userId,
                'outline' => json_encode($outline['sections'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)],
        );
    }

    public function failOutline(int $userId, int $id, ?string $error): void
    {
        $this->run('UPDATE course_drafts SET started_at = NULL, error = :error WHERE draft_id = :id AND user_id = :user', ['error' => $error, 'id' => $id, 'user' => $userId]);
    }

    /**
     * Fix the (edited) outline and set up its lessons for writing. False when that was already done.
     *
     * @param array{title:string,description:string,sections:list<array{title:string,lessons:list<array{title:string,covers:string}>}>} $outline
     */
    public function approve(int $userId, int $id, array $outline): bool
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $draft = $this->get($userId, $id);
            if ($draft === null || $draft['sections'] === null || $draft['lessons'] !== []) {
                $this->db->exec('ROLLBACK');

                return false;
            }
            $this->saveOutline($userId, $id, $outline);
            $position = 0;
            foreach ($outline['sections'] as $i => $section) {
                foreach ($section['lessons'] as $lesson) {
                    $this->run('INSERT INTO draft_lessons (draft_id, position, section, section_no, title, covers) VALUES (:id, :position, :section, :no, :title, :covers)',
                        ['id' => $id, 'position' => ++$position, 'section' => $section['title'], 'no' => $i + 1, 'title' => $lesson['title'], 'covers' => $lesson['covers']]);
                }
            }
            $this->db->exec('COMMIT');

            return true;
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    /**
     * Take the lock for writing one lesson. False when another lesson of the draft is being written,
     * or this one is already written and `$rewrite` is false.
     */
    public function claimLesson(int $userId, int $id, int $position, bool $rewrite): bool
    {
        $now = ($this->clock)();

        return $this->run(
            'UPDATE draft_lessons SET started_at = :now, error = NULL
             WHERE draft_id = :id AND position = :position' . ($rewrite ? '' : ' AND content IS NULL') . '
               AND EXISTS (SELECT 1 FROM course_drafts WHERE draft_id = :id2 AND user_id = :user)
               AND NOT EXISTS (SELECT 1 FROM draft_lessons o WHERE o.draft_id = :id3 AND o.started_at > :stale)',
            ['now' => $now, 'id' => $id, 'position' => $position, 'id2' => $id, 'user' => $userId, 'id3' => $id, 'stale' => $now - self::STALE],
        ) === 1;
    }

    /** Call only after claimLesson() (which checks the owner). */
    public function saveLesson(int $id, int $position, string $content): void
    {
        $this->run('UPDATE draft_lessons SET content = :content, started_at = NULL, error = NULL WHERE draft_id = :id AND position = :position', ['content' => $content, 'id' => $id, 'position' => $position]);
        $this->run('UPDATE course_drafts SET updated_at = :now WHERE draft_id = :id', ['now' => ($this->clock)(), 'id' => $id]);
    }

    /** Release the lock; a lesson being rewritten keeps its old text. */
    public function failLesson(int $id, int $position, ?string $error): void
    {
        $this->run('UPDATE draft_lessons SET started_at = NULL, error = :error WHERE draft_id = :id AND position = :position', ['error' => $error, 'id' => $id, 'position' => $position]);
    }

    public function delete(int $userId, int $id): bool
    {
        return $this->run('DELETE FROM course_drafts WHERE draft_id = :id AND user_id = :user', ['id' => $id, 'user' => $userId]) === 1;
    }

    /** Everything kept for an account (account deletion). */
    public function deleteFor(int $userId): void
    {
        $this->run('DELETE FROM course_drafts WHERE user_id = :user', ['user' => $userId]);
        $this->run('DELETE FROM course_writes WHERE user_id = :user', ['user' => $userId]);
    }

    /**
     * Count one model call against the daily limits (a limit of 0 is off). Checked and recorded in one
     * transaction, and counted even if the model then fails, because the call is what costs money.
     *
     * @param 'outline'|'lesson' $kind
     * @return string|null null when allowed, else what to tell the user
     */
    public function reserve(int $userId, string $kind, int $perAccount, int $global): ?string
    {
        $now = ($this->clock)();
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $this->run('DELETE FROM course_writes WHERE created_at <= :before', ['before' => $now - 86400]);
            $used = $this->all('SELECT COUNT(*) AS n, COALESCE(SUM(user_id = :user), 0) AS mine FROM course_writes WHERE kind = :kind', ['user' => $userId, 'kind' => $kind])[0];
            $what = $kind === 'outline' ? 'outlines' : 'lessons';
            $blocked = match (true) {
                $perAccount > 0 && (int) $used['mine'] >= $perAccount => "You've used today's limit of $perAccount AI-written $what. What is written so far is kept: carry on tomorrow.",
                $global > 0 && (int) $used['n'] >= $global => "The site has written as many $what as it can today. What is written so far is kept: carry on tomorrow.",
                default => null,
            };
            if ($blocked === null) {
                $this->run('INSERT INTO course_writes (user_id, kind, created_at) VALUES (:user, :kind, :now)', ['user' => $userId, 'kind' => $kind, 'now' => $now]);
            }
            $this->db->exec('COMMIT');

            return $blocked;
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    /**
     * The finished draft as text for CourseBuilder::build(), or null while a lesson is missing.
     *
     * @param array<string,mixed> $draft from get()
     */
    public static function text(array $draft): ?string
    {
        $text = '';
        $section = 0;
        foreach ($draft['lessons'] as $lesson) {
            if ($lesson['content'] === null) {
                return null;
            }
            if ($lesson['section_no'] !== $section) {
                $section = $lesson['section_no'];
                $text .= "# {$lesson['section']}\n\n";
            }
            $text .= "## {$lesson['title']}\n\n{$lesson['content']}\n\n";
        }

        return $text === '' ? null : $text;
    }

    /** @param array<string,int|string|null> $params */
    private function statement(string $sql, array $params): \PDOStatement
    {
        $stmt = $this->db->prepare($sql);
        foreach ($params as $name => $value) {
            $stmt->bindValue($name, $value, is_int($value) ? PDO::PARAM_INT : ($value === null ? PDO::PARAM_NULL : PDO::PARAM_STR));
        }
        $stmt->execute();

        return $stmt;
    }

    /** @param array<string,int|string|null> $params */
    private function run(string $sql, array $params): int
    {
        return $this->statement($sql, $params)->rowCount();
    }

    /**
     * @param array<string,int|string|null> $params
     * @return list<array<string,mixed>>
     */
    private function all(string $sql, array $params): array
    {
        return $this->statement($sql, $params)->fetchAll(PDO::FETCH_ASSOC);
    }
}
