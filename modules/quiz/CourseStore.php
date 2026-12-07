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
 * the filesystem. A course is visible when it is published, public and has at
 * least one lesson; anything else answers null, so a URL doesn't reveal that a
 * draft or private course exists. (Owners seeing their own private courses
 * comes with accounts; see plan.md.)
 */
final class CourseStore
{
    /** Slug format (D15): lowercase letters and digits in hyphen-separated words. */
    public const SLUG = '[a-z0-9]+(?:-[a-z0-9]+)*';
    public const SLUG_MAX = 80;

    private const VISIBLE = "c.status = 'published' AND c.visibility = 'public'"
        . ' AND EXISTS (SELECT 1 FROM lessons x WHERE x.course_id = c.course_id)';

    public function __construct(private readonly PDO $db)
    {
    }

    public static function isSlug(string $value): bool
    {
        return strlen($value) <= self::SLUG_MAX && preg_match('/^' . self::SLUG . '$/D', $value) === 1;
    }

    /**
     * Visible courses for the course list, by title.
     *
     * @return list<array{slug:string,title:string,description:string,sections:int,lessons:int}>
     */
    public function listed(): array
    {
        $rows = $this->db->query(
            'SELECT c.slug, c.title, c.description,
                    (SELECT COUNT(*) FROM sections s WHERE s.course_id = c.course_id) AS sections,
                    (SELECT COUNT(*) FROM lessons l WHERE l.course_id = c.course_id) AS lessons
             FROM courses c WHERE ' . self::VISIBLE . ' ORDER BY c.title COLLATE NOCASE, c.slug'
        )->fetchAll(PDO::FETCH_ASSOC);

        return array_map(static fn (array $r): array => [
            'slug' => (string) $r['slug'],
            'title' => (string) $r['title'],
            'description' => (string) $r['description'],
            'sections' => (int) $r['sections'],
            'lessons' => (int) $r['lessons'],
        ], $rows);
    }

    /**
     * One visible course with its sections and lesson titles (no lesson text).
     *
     * @return array{slug:string,title:string,description:string,sections:list<array{position:int,title:string,description:string,lessons:list<array{position:int,slug:string,title:string}>}>}|null
     */
    public function course(string $slug): ?array
    {
        $course = $this->findCourse($slug, true);
        if ($course === null) {
            return null;
        }

        return [
            'slug' => $course['slug'],
            'title' => $course['title'],
            'description' => $course['description'],
            'sections' => $this->sections((int) $course['course_id'], false),
        ];
    }

    /**
     * One lesson of a visible course, with what the quiz page and the prompt need.
     *
     * @return array{course:string,courseTitle:string,section:string,sectionPosition:int,lesson:string,title:string,position:int,content:string}|null
     */
    public function lesson(string $course, string $lesson): ?array
    {
        if (!self::isSlug($course) || !self::isSlug($lesson)) {
            return null;
        }

        $stmt = $this->db->prepare(
            'SELECT c.slug AS course, c.title AS course_title, s.title AS section, s.position AS section_position,
                    l.slug AS lesson, l.title, l.position, l.content
             FROM courses c
             JOIN lessons l ON l.course_id = c.course_id
             JOIN sections s ON s.section_id = l.section_id
             WHERE c.slug = :course AND l.slug = :lesson AND ' . self::VISIBLE
        );
        $stmt->execute(['course' => $course, 'lesson' => $lesson]);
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
        ];
    }

    /**
     * A course in the seed file format (D14), whatever its status. Used by
     * CourseImport to tell whether a re-import changes anything, and usable as
     * an export or backup.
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

    /** @return array{course_id:int,slug:string,title:string,description:string}|null */
    private function findCourse(string $slug, bool $visibleOnly): ?array
    {
        if (!self::isSlug($slug)) {
            return null;
        }

        $stmt = $this->db->prepare(
            'SELECT c.course_id, c.slug, c.title, c.description FROM courses c WHERE c.slug = :slug'
            . ($visibleOnly ? ' AND ' . self::VISIBLE : '')
        );
        $stmt->execute(['slug' => $slug]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : [
            'course_id' => (int) $row['course_id'],
            'slug' => (string) $row['slug'],
            'title' => (string) $row['title'],
            'description' => (string) $row['description'],
        ];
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
