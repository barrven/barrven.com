<?php

declare(strict_types=1);

namespace Modules\Quiz;

use PDO;

/**
 * Reads courses, sections and lessons from the module's SQLite database
 * (decisions.md D14). The only class that reads courses, like Blog\PostStore.
 * CourseImport writes them.
 *
 * Lessons are looked up by slug, never by path, so request values can't reach
 * the filesystem. A course is visible to a viewer when it is published, has at
 * least one lesson, and is public or owned by that viewer (D21); anything else
 * answers null, so a URL doesn't reveal that a draft or private course exists.
 */
final class CourseStore
{
    /** Slug format (D15): lowercase letters and digits in hyphen-separated words. */
    public const SLUG = '[a-z0-9]+(?:-[a-z0-9]+)*';
    public const SLUG_MAX = 80;

    /** Most courses one account may own (D21). */
    public const MAX_OWNED = 10;

    private const HAS_LESSONS = ' AND EXISTS (SELECT 1 FROM lessons x WHERE x.course_id = c.course_id)';

    /** The course list: built-in courses and users' public courses (D23). Private ones are never listed. */
    private const LISTED = "c.status = 'published' AND c.visibility = 'public'" . self::HAS_LESSONS;

    public const SEARCH_MAX_LENGTH = 100;
    private const SEARCH_MAX_TERMS = 5;

    /**
     * Who may open a course: anyone if it is public, and its owner if it is private.
     * Binds :viewer (the signed-in account id, or NULL).
     */
    private const VISIBLE = "c.status = 'published' AND (c.visibility = 'public' OR (c.owner_id IS NOT NULL AND c.owner_id = :viewer))"
        . self::HAS_LESSONS;

    public function __construct(private readonly PDO $db)
    {
    }

    public static function isSlug(string $value): bool
    {
        return strlen($value) <= self::SLUG_MAX && preg_match('/^' . self::SLUG . '$/D', $value) === 1;
    }

    /**
     * The public course list: built-in courses first, then users' public ones, each by title.
     * `$search` keeps the courses whose title or description contains every word of it
     * (case-insensitive, at most SEARCH_MAX_TERMS words).
     *
     * @return list<array{slug:string,title:string,description:string,builtin:bool,sections:int,lessons:int}>
     */
    public function listed(string $search = ''): array
    {
        $terms = preg_split('/\s+/u', mb_substr(trim($search), 0, self::SEARCH_MAX_LENGTH), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $terms = array_slice($terms, 0, self::SEARCH_MAX_TERMS);
        $where = '';
        foreach (array_keys($terms) as $i) {
            $where .= " AND (c.title LIKE :t$i ESCAPE '\\' OR c.description LIKE :t$i ESCAPE '\\')";
        }

        $stmt = $this->db->prepare(
            'SELECT c.slug, c.title, c.description, (c.owner_id IS NULL) AS builtin,
                    (SELECT COUNT(*) FROM sections s WHERE s.course_id = c.course_id) AS sections,
                    (SELECT COUNT(*) FROM lessons l WHERE l.course_id = c.course_id) AS lessons
             FROM courses c WHERE ' . self::LISTED . $where
            . ' ORDER BY (c.owner_id IS NULL) DESC, c.title COLLATE NOCASE, c.slug'
        );
        foreach ($terms as $i => $term) {
            $stmt->bindValue("t$i", '%' . addcslashes($term, '\\%_') . '%');
        }
        $stmt->execute();

        return array_map(static fn (array $r): array => [
            'slug' => (string) $r['slug'],
            'title' => (string) $r['title'],
            'description' => (string) $r['description'],
            'builtin' => (int) $r['builtin'] === 1,
            'sections' => (int) $r['sections'],
            'lessons' => (int) $r['lessons'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * One course the viewer may open, with its sections and lesson titles (no
     * lesson text). `owned` is true when the viewer made it; `readable` when its text
     * may be shown on study pages (D28), rather than only being quizzed on.
     *
     * @return array{slug:string,title:string,description:string,visibility:string,owned:bool,builtin:bool,readable:bool,aiWritten:bool,sections:list<array{position:int,title:string,description:string,lessons:list<array{position:int,slug:string,title:string}>}>}|null
     */
    public function course(string $slug, ?int $viewer = null): ?array
    {
        $course = $this->findCourse($slug, true, $viewer);
        if ($course === null) {
            return null;
        }

        return [
            'slug' => $course['slug'],
            'title' => $course['title'],
            'description' => $course['description'],
            'visibility' => $course['visibility'],
            'owned' => $viewer !== null && $course['owner_id'] === $viewer,
            'builtin' => $course['owner_id'] === null,
            'readable' => $course['readable'],
            'aiWritten' => $course['ai_written'],
            'sections' => $this->sections((int) $course['course_id'], false),
        ];
    }

    /**
     * One lesson of a course the viewer may open, with what the quiz page, the study page and the prompt need.
     * Check `readable` before showing `content` to anyone (D28).
     *
     * @return array{course:string,courseTitle:string,section:string,sectionPosition:int,lesson:string,title:string,position:int,content:string,readable:bool,aiWritten:bool}|null
     */
    public function lesson(string $course, string $lesson, ?int $viewer = null): ?array
    {
        if (!self::isSlug($course) || !self::isSlug($lesson)) {
            return null;
        }

        $stmt = $this->db->prepare(
            'SELECT c.slug AS course, c.title AS course_title, s.title AS section, s.position AS section_position,
                    l.slug AS lesson, l.title, l.position, l.content, c.readable, c.ai_written
             FROM courses c
             JOIN lessons l ON l.course_id = c.course_id
             JOIN sections s ON s.section_id = l.section_id
             WHERE c.slug = :course AND l.slug = :lesson AND ' . self::VISIBLE
        );
        $stmt->bindValue('course', $course);
        $stmt->bindValue('lesson', $lesson);
        self::bindViewer($stmt, $viewer);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        return [
            'course' => (string) $row['course'],
            'courseTitle' => (string) $row['course_title'],
            'section' => (string) $row['section'],
            'sectionPosition' => (int) $row['section_position'],
            'lesson' => (string) $row['lesson'],
            'title' => (string) $row['title'],
            'position' => (int) $row['position'],
            'content' => (string) $row['content'],
            'readable' => (int) $row['readable'] === 1,
            'aiWritten' => (int) $row['ai_written'] === 1,
        ];
    }

    /**
     * The lessons of these courses whose text the viewer may read (D28), for links to saved lessons (D31).
     *
     * @param list<int> $courseIds
     * @return array<string,array{course:string,courseTitle:string,lesson:string,title:string}> keyed `<course id>/<lesson slug>`
     */
    public function readableLessons(array $courseIds, ?int $viewer): array
    {
        $ids = implode(',', array_unique(array_map('intval', $courseIds)));
        $stmt = $this->db->prepare(
            "SELECT c.course_id, c.slug AS course, c.title AS course_title, l.slug AS lesson, l.title
             FROM courses c JOIN lessons l ON l.course_id = c.course_id
             WHERE c.course_id IN ($ids) AND c.readable = 1 AND " . self::VISIBLE
        );
        self::bindViewer($stmt, $viewer);
        $stmt->execute();
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[$row['course_id'] . '/' . $row['lesson']] = [
                'course' => (string) $row['course'],
                'courseTitle' => (string) $row['course_title'],
                'lesson' => (string) $row['lesson'],
                'title' => (string) $row['title'],
            ];
        }

        return $out;
    }

    /**
     * A course in the seed file format (D14), whatever its status. Used by
     * CourseImport to tell whether a re-import changes anything, and usable as
     * an export or backup (it leaves out the seed file's optional `readable`, D28).
     *
     * @return array{format:int,slug:string,title:string,description:string,sections:list<array{title:string,description:string,lessons:list<array{slug:string,title:string,content:string}>}>}|null
     */
    public function export(string $slug): ?array
    {
        $course = $this->findCourse($slug, false);
        if ($course === null) {
            return null;
        }

        $sections = array_map(static fn (array $s): array => [
            'title' => $s['title'],
            'description' => $s['description'],
            'lessons' => array_map(static fn (array $l): array => [
                'slug' => $l['slug'],
                'title' => $l['title'],
                'content' => $l['content'],
            ], $s['lessons']),
        ], $this->sections((int) $course['course_id'], true));

        return [
            'format' => CourseImport::FORMAT,
            'slug' => $course['slug'],
            'title' => $course['title'],
            'description' => $course['description'],
            'sections' => $sections,
        ];
    }

    /** @return array{course_id:int,slug:string,title:string,description:string,visibility:string,owner_id:?int,readable:bool,ai_written:bool}|null */
    private function findCourse(string $slug, bool $visibleOnly, ?int $viewer = null): ?array
    {
        if (!self::isSlug($slug)) {
            return null;
        }

        $stmt = $this->db->prepare(
            'SELECT c.course_id, c.slug, c.title, c.description, c.visibility, c.owner_id, c.readable, c.ai_written FROM courses c WHERE c.slug = :slug'
            . ($visibleOnly ? ' AND ' . self::VISIBLE : '')
        );
        $stmt->bindValue('slug', $slug);
        if ($visibleOnly) {
            self::bindViewer($stmt, $viewer);
        }
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : [
            'course_id' => (int) $row['course_id'],
            'slug' => (string) $row['slug'],
            'title' => (string) $row['title'],
            'description' => (string) $row['description'],
            'visibility' => (string) $row['visibility'],
            'owner_id' => $row['owner_id'] === null ? null : (int) $row['owner_id'],
            'readable' => (int) $row['readable'] === 1,
            'ai_written' => (int) $row['ai_written'] === 1,
        ];
    }

    private static function bindViewer(\PDOStatement $stmt, ?int $viewer): void
    {
        $viewer === null ? $stmt->bindValue('viewer', null, PDO::PARAM_NULL) : $stmt->bindValue('viewer', $viewer, PDO::PARAM_INT);
    }

    /**
     * An account's own courses, newest first, whatever their visibility.
     *
     * @return list<array{slug:string,title:string,description:string,visibility:string,sections:int,lessons:int}>
     */
    public function ownedBy(int $userId): array
    {
        $stmt = $this->db->prepare(
            'SELECT c.slug, c.title, c.description, c.visibility,
                    (SELECT COUNT(*) FROM sections s WHERE s.course_id = c.course_id) AS sections,
                    (SELECT COUNT(*) FROM lessons l WHERE l.course_id = c.course_id) AS lessons
             FROM courses c WHERE c.owner_id = :owner ORDER BY c.created_at DESC, c.course_id DESC'
        );
        $stmt->bindValue('owner', $userId, PDO::PARAM_INT);
        $stmt->execute();

        return array_map(static fn (array $r): array => [
            'slug' => (string) $r['slug'],
            'title' => (string) $r['title'],
            'description' => (string) $r['description'],
            'visibility' => (string) $r['visibility'],
            'sections' => (int) $r['sections'],
            'lessons' => (int) $r['lessons'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * The owner's course in the seed file format, for editing; null when the account
     * has no such course (a built-in course, or someone else's, answers null too).
     *
     * @return array{format:int,slug:string,title:string,description:string,sections:list<array{title:string,description:string,lessons:list<array{slug:string,title:string,content:string}>}>}|null
     */
    public function ownedExport(int $userId, string $slug): ?array
    {
        $course = $this->findCourse($slug, false);

        return $course !== null && $course['owner_id'] === $userId ? $this->export($slug) : null;
    }

    /** Make the owner's course private or public. False when the owner has no such course. */
    public function setVisibility(int $userId, string $slug, string $visibility): bool
    {
        if (!in_array($visibility, ['private', 'public'], true) || !self::isSlug($slug)) {
            return false;
        }
        $stmt = $this->db->prepare('UPDATE courses SET visibility = :visibility, updated_at = :now WHERE slug = :slug AND owner_id = :owner');
        $stmt->bindValue('visibility', $visibility);
        $stmt->bindValue('now', time(), PDO::PARAM_INT);
        $stmt->bindValue('slug', $slug);
        $stmt->bindValue('owner', $userId, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->rowCount() === 1;
    }

    /** Every course the account made, with its sections, lessons and pictures (account deletion). */
    public function deleteAllFor(int $userId): void
    {
        $images = new CourseImages($this->db);
        $files = $images->filesOf($userId);
        $stmt = $this->db->prepare('DELETE FROM courses WHERE owner_id = :owner');
        $stmt->bindValue('owner', $userId, PDO::PARAM_INT);
        $stmt->execute();
        $images->unlink($files);
    }

    /** Delete the owner's course with its sections, lessons and pictures. False when the owner has no such course. */
    public function delete(int $userId, string $slug): bool
    {
        if (!self::isSlug($slug)) {
            return false;
        }
        $images = new CourseImages($this->db);
        $files = $images->filesOf($userId, $slug);
        $stmt = $this->db->prepare('DELETE FROM courses WHERE slug = :slug AND owner_id = :owner');
        $stmt->bindValue('slug', $slug);
        $stmt->bindValue('owner', $userId, PDO::PARAM_INT);
        $stmt->execute();
        if ($stmt->rowCount() !== 1) {
            return false;
        }
        $images->unlink($files);

        return true;
    }

    /** @return list<array{position:int,title:string,description:string,lessons:list<array<string,mixed>>}> */
    private function sections(int $courseId, bool $withContent): array
    {
        $stmt = $this->db->prepare(
            'SELECT section_id, position, title, description FROM sections WHERE course_id = :course ORDER BY position'
        );
        $stmt->bindValue('course', $courseId, PDO::PARAM_INT);
        $stmt->execute();
        $sections = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $sections[(int) $row['section_id']] = [
                'position' => (int) $row['position'],
                'title' => (string) $row['title'],
                'description' => (string) $row['description'],
                'lessons' => [],
            ];
        }

        $stmt = $this->db->prepare(
            'SELECT section_id, position, slug, title' . ($withContent ? ', content' : '')
            . ' FROM lessons WHERE course_id = :course ORDER BY position'
        );
        $stmt->bindValue('course', $courseId, PDO::PARAM_INT);
        $stmt->execute();
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $lesson = ['position' => (int) $row['position'], 'slug' => (string) $row['slug'], 'title' => (string) $row['title']];
            if ($withContent) {
                $lesson['content'] = (string) $row['content'];
            }
            $sections[(int) $row['section_id']]['lessons'][] = $lesson;
        }

        return array_values($sections);
    }
}
