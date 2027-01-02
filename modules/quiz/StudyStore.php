<?php

declare(strict_types=1);

namespace Modules\Quiz;

use PDO;

/**
 * A reader's bookmarks and notes (decisions.md D31). Every query is scoped to the account.
 * Whether the reader may open a lesson is CourseStore's business: callers pass a lesson it
 * returned, and saved() links only to lessons it says are still readable.
 */
final class StudyStore
{
    public const MAX_NOTE = 5000;
    public const MAX_NOTES = 2000;      // per account
    public const MAX_BOOKMARKS = 500;   // per account

    public function __construct(private readonly PDO $db)
    {
    }

    /** @param array{course:string,lesson:string} $lesson from CourseStore::lesson(). False when the account is at its limit. */
    public function bookmark(int $userId, array $lesson, bool $on): bool
    {
        if (!$on) {
            $this->run('DELETE FROM lesson_bookmarks WHERE user_id = :user AND lesson_slug = :lesson
                        AND course_id = (SELECT course_id FROM courses WHERE slug = :course)',
                ['user' => $userId, 'lesson' => $lesson['lesson'], 'course' => $lesson['course']]);

            return true;
        }
        $this->run('INSERT OR IGNORE INTO lesson_bookmarks (user_id, course_id, lesson_slug, created_at)
                    SELECT :user, course_id, :lesson, :now FROM courses WHERE slug = :course
                    AND (SELECT COUNT(*) FROM lesson_bookmarks WHERE user_id = :user) < :max',
            ['user' => $userId, 'lesson' => $lesson['lesson'], 'course' => $lesson['course'], 'now' => time(), 'max' => self::MAX_BOOKMARKS]);

        return $this->isBookmarked($userId, $lesson);
    }

    /** @param array{course:string,lesson:string} $lesson */
    public function isBookmarked(int $userId, array $lesson): bool
    {
        return $this->run('SELECT 1 FROM lesson_bookmarks b JOIN courses c ON c.course_id = b.course_id
                           WHERE b.user_id = :user AND c.slug = :course AND b.lesson_slug = :lesson',
            ['user' => $userId, 'course' => $lesson['course'], 'lesson' => $lesson['lesson']])->fetchColumn() !== false;
    }

    /**
     * Save the note on one part of a lesson; an empty one deletes it. False when the account is at its limit.
     *
     * @param array{course:string,courseTitle:string,lesson:string,title:string} $lesson
     */
    public function saveNote(int $userId, array $lesson, string $part, string $body): bool
    {
        $at = ['user' => $userId, 'course' => $lesson['course'], 'lesson' => $lesson['lesson'], 'part' => $part];
        if ($body === '') {
            $this->run('DELETE FROM lesson_notes WHERE user_id = :user AND lesson_slug = :lesson AND part = :part
                        AND course_id = (SELECT course_id FROM courses WHERE slug = :course)', $at);

            return true;
        }
        $known = array_key_exists($part, $this->notes($userId, $lesson));
        $count = (int) $this->run('SELECT COUNT(*) FROM lesson_notes WHERE user_id = :user', ['user' => $userId])->fetchColumn();
        if (!$known && $count >= self::MAX_NOTES) {
            return false;
        }
        $this->run('INSERT INTO lesson_notes (user_id, course_id, course_title, lesson_slug, lesson_title, part, body, updated_at)
                    SELECT :user, course_id, :course_title, :lesson, :lesson_title, :part, :body, :now FROM courses WHERE slug = :course
                    ON CONFLICT (user_id, course_id, lesson_slug, part) DO UPDATE SET
                        body = excluded.body, course_title = excluded.course_title, lesson_title = excluded.lesson_title, updated_at = excluded.updated_at',
            $at + ['course_title' => $lesson['courseTitle'], 'lesson_title' => $lesson['title'], 'body' => $body, 'now' => time()]);

        return true;
    }

    /**
     * The account's notes on one lesson.
     *
     * @param array{course:string,lesson:string} $lesson
     * @return array<string,string> part => note
     */
    public function notes(int $userId, array $lesson): array
    {
        $rows = $this->run('SELECT n.part, n.body FROM lesson_notes n JOIN courses c ON c.course_id = n.course_id
                            WHERE n.user_id = :user AND c.slug = :course AND n.lesson_slug = :lesson ORDER BY n.note_id',
            ['user' => $userId, 'course' => $lesson['course'], 'lesson' => $lesson['lesson']])->fetchAll(PDO::FETCH_ASSOC);

        return array_combine(array_map('strval', array_column($rows, 'part')), array_map('strval', array_column($rows, 'body')));
    }

    public function deleteNote(int $userId, int $noteId): void
    {
        $this->run('DELETE FROM lesson_notes WHERE note_id = :id AND user_id = :user', ['id' => $noteId, 'user' => $userId]);
    }

    /**
     * What the account has saved in one course, for its lesson list.
     *
     * @return array{bookmarks:array<string,true>,notes:array<string,int>} by lesson slug
     */
    public function inCourse(int $userId, string $course): array
    {
        $at = ['user' => $userId, 'course' => $course];
        $of = 'JOIN courses c ON c.course_id = x.course_id WHERE x.user_id = :user AND c.slug = :course';

        return [
            'bookmarks' => array_fill_keys($this->run("SELECT x.lesson_slug FROM lesson_bookmarks x $of", $at)->fetchAll(PDO::FETCH_COLUMN), true),
            'notes' => array_map('intval', $this->run("SELECT x.lesson_slug, COUNT(*) FROM lesson_notes x $of GROUP BY x.lesson_slug", $at)->fetchAll(PDO::FETCH_KEY_PAIR)),
        ];
    }

    /**
     * Everything the account has saved. Bookmarks: newest first, only lessons it can still read.
     * Notes: all of them, grouped by lesson, with `url` null when the lesson can no longer be read.
     *
     * @return array{bookmarks:list<array{course:string,courseTitle:string,lesson:string,title:string}>,
     *               notes:list<array{courseTitle:string,title:string,url:?string,notes:list<array{id:int,part:string,body:string}>}>}
     */
    public function saved(int $userId): array
    {
        $marks = $this->run('SELECT course_id, lesson_slug FROM lesson_bookmarks WHERE user_id = :user ORDER BY bookmark_id DESC', ['user' => $userId])->fetchAll(PDO::FETCH_ASSOC);
        $notes = $this->run('SELECT note_id, course_id, course_title, lesson_slug, lesson_title, part, body FROM lesson_notes
                             WHERE user_id = :user ORDER BY course_title COLLATE NOCASE, course_id, note_id', ['user' => $userId])->fetchAll(PDO::FETCH_ASSOC);
        $ids = array_map('intval', array_filter(array_merge(array_column($marks, 'course_id'), array_column($notes, 'course_id'))));
        $open = (new CourseStore($this->db))->readableLessons($ids, $userId);

        $bookmarks = [];
        foreach ($marks as $mark) {
            $lesson = $open[$mark['course_id'] . '/' . $mark['lesson_slug']] ?? null;
            if ($lesson !== null) {
                $bookmarks[] = $lesson;
            }
        }
        $groups = [];
        foreach ($notes as $note) {
            $lesson = $open[$note['course_id'] . '/' . $note['lesson_slug']] ?? null;
            $key = ($note['course_id'] ?? 'gone ' . $note['course_title']) . '/' . $note['lesson_slug'];
            $groups[$key] ??= [
                'courseTitle' => $lesson['courseTitle'] ?? (string) $note['course_title'],
                'title' => $lesson['title'] ?? (string) $note['lesson_title'],
                'url' => $lesson === null ? null : '/quiz/' . $lesson['course'] . '/' . $lesson['lesson'] . '/study',
                'notes' => [],
            ];
            $groups[$key]['notes'][] = ['id' => (int) $note['note_id'], 'part' => (string) $note['part'], 'body' => (string) $note['body']];
        }

        return ['bookmarks' => $bookmarks, 'notes' => array_values($groups)];
    }

    /** Account deletion. */
    public function deleteFor(int $userId): void
    {
        $this->run('DELETE FROM lesson_bookmarks WHERE user_id = :user', ['user' => $userId]);
        $this->run('DELETE FROM lesson_notes WHERE user_id = :user', ['user' => $userId]);
    }

    /** @param array<string,int|string> $values */
    private function run(string $sql, array $values): \PDOStatement
    {
        $stmt = $this->db->prepare($sql);
        foreach ($values as $name => $value) {
            $stmt->bindValue($name, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->execute();

        return $stmt;
    }
}
