<?php

declare(strict_types=1);

namespace Modules\Quiz;

use PDO;

/**
 * Loads a built-in course from a seed file (data/seed/<slug>.json, format in
 * decisions.md D14) into the database. Run by bin/import-course.php.
 *
 * Safe to run again: the course is matched by slug, and its sections and
 * lessons are replaced in one transaction. When nothing in the file differs
 * from what is stored, nothing is written. Built-in courses are stored as
 * published and public with no owner; a course that belongs to a user is
 * never overwritten.
 */
final class CourseImport
{
    public const FORMAT = 1;
    public const MAX_TITLE = 200;
    public const MAX_DESCRIPTION = 2000;

    /**
     * Course slugs kept for fixed routes under /quiz, now or planned (D15:
     * fixed routes are registered before the slug routes and win).
     */
    public const RESERVED = ['api', 'new'];

    /** @var \Closure(): int */
    private \Closure $clock;

    /** @param \Closure|null $clock returns the current Unix time (tests pass a fake) */
    public function __construct(private readonly PDO $db, ?\Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): int => time();
    }

    /**
     * Everything wrong with a decoded seed file, as "path: problem" lines.
     * Empty when the file can be imported.
     *
     * @return list<string>
     */
    public static function validate(mixed $data): array
    {
        if (!self::isObject($data) || $data === []) {
            return ['The file must contain a JSON object.'];
        }

        $problems = [];
        if (($data['format'] ?? null) !== self::FORMAT) {
            $problems[] = 'format: must be ' . self::FORMAT . '.';
        }
        $slug = $data['slug'] ?? null;
        if (!is_string($slug) || !CourseStore::isSlug($slug)) {
            $problems[] = 'slug: must be lowercase words of a-z and 0-9 joined by hyphens, at most ' . CourseStore::SLUG_MAX . ' characters.';
        } elseif (in_array($slug, self::RESERVED, true)) {
            $problems[] = "slug: \"$slug\" is reserved for a fixed route.";
        }
        self::checkTitle($data['title'] ?? null, 'title', $problems);
        self::checkDescription($data['description'] ?? '', 'description', $problems);

        $sections = $data['sections'] ?? null;
        if (!is_array($sections) || !array_is_list($sections)) {
            $problems[] = 'sections: must be a list.';
            return $problems;
        }

        $slugs = [];
        foreach ($sections as $i => $section) {
            $at = "sections[$i]";
            if (!self::isObject($section)) {
                $problems[] = "$at: must be an object.";
                continue;
            }
            self::checkTitle($section['title'] ?? null, "$at.title", $problems);
            self::checkDescription($section['description'] ?? '', "$at.description", $problems);

            $lessons = $section['lessons'] ?? null;
            if (!is_array($lessons) || !array_is_list($lessons)) {
                $problems[] = "$at.lessons: must be a list.";
                continue;
            }
            foreach ($lessons as $j => $lesson) {
                $lat = "$at.lessons[$j]";
                if (!self::isObject($lesson)) {
                    $problems[] = "$lat: must be an object.";
                    continue;
                }
                $lslug = $lesson['slug'] ?? null;
                if (!is_string($lslug) || !CourseStore::isSlug($lslug)) {
                    $problems[] = "$lat.slug: must be lowercase words of a-z and 0-9 joined by hyphens, at most " . CourseStore::SLUG_MAX . ' characters.';
                } elseif (isset($slugs[$lslug])) {
                    $problems[] = "$lat.slug: \"$lslug\" is already used by {$slugs[$lslug]}.";
                } else {
                    $slugs[$lslug] = $lat;
                }
                self::checkTitle($lesson['title'] ?? null, "$lat.title", $problems);
                $content = $lesson['content'] ?? null;
                if (!is_string($content) || trim($content) === '' || !mb_check_encoding($content, 'UTF-8')) {
                    $problems[] = "$lat.content: must be non-empty UTF-8 text.";
                }
            }
        }

        return $problems;
    }

    /**
     * Import a decoded seed file.
     *
     * @return array{result:'created'|'updated'|'unchanged',slug:string,sections:int,lessons:int}
     * @throws \InvalidArgumentException when the file is invalid (message lists the problems)
     *         or the slug belongs to a user's course
     */
    public function import(mixed $data): array
    {
        $problems = self::validate($data);
        if ($problems !== []) {
            throw new \InvalidArgumentException(implode("\n", $problems));
        }

        $course = self::normalize($data);
        $summary = [
            'slug' => $course['slug'],
            'sections' => count($course['sections']),
            'lessons' => array_sum(array_map(static fn (array $s): int => count($s['lessons']), $course['sections'])),
        ];

        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $stmt = $this->db->prepare('SELECT course_id, owner_id, status, visibility FROM courses WHERE slug = ?');
            $stmt->execute([$course['slug']]);
            $existing = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($existing !== false && $existing['owner_id'] !== null) {
                throw new \InvalidArgumentException("slug: \"{$course['slug']}\" belongs to a user's course; a seed file can't replace it.");
            }

            $unchanged = $existing !== false
                && $existing['status'] === 'published'
                && $existing['visibility'] === 'public'
                && (new CourseStore($this->db))->export($course['slug']) === $course;

            if ($unchanged) {
                $this->db->exec('COMMIT');
                return ['result' => 'unchanged'] + $summary;
            }

            $now = ($this->clock)();
            if ($existing === false) {
                $this->db->prepare(
                    "INSERT INTO courses (slug, title, description, owner_id, status, visibility, created_at, updated_at)
                     VALUES (?, ?, ?, NULL, 'published', 'public', ?, ?)"
                )->execute([$course['slug'], $course['title'], $course['description'], $now, $now]);
                $courseId = (int) $this->db->lastInsertId();
            } else {
                $courseId = (int) $existing['course_id'];
                $update = $this->db->prepare(
                    "UPDATE courses SET title = ?, description = ?, status = 'published', visibility = 'public', updated_at = ?
                     WHERE course_id = ?"
                );
                $update->bindValue(1, $course['title']);
                $update->bindValue(2, $course['description']);
                $update->bindValue(3, $now, PDO::PARAM_INT);
                $update->bindValue(4, $courseId, PDO::PARAM_INT);
                $update->execute();
            }

            $this->replaceContent($courseId, $course['sections']);
            $this->db->exec('COMMIT');
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }

        return ['result' => $existing === false ? 'created' : 'updated'] + $summary;
    }

    /** @param list<array{title:string,description:string,lessons:list<array{slug:string,title:string,content:string}>}> $sections */
    private function replaceContent(int $courseId, array $sections): void
    {
        foreach (['DELETE FROM lessons WHERE course_id = ?', 'DELETE FROM sections WHERE course_id = ?'] as $sql) {
            $delete = $this->db->prepare($sql);
            $delete->bindValue(1, $courseId, PDO::PARAM_INT);
            $delete->execute();
        }

        $insertSection = $this->db->prepare(
            'INSERT INTO sections (course_id, position, title, description) VALUES (?, ?, ?, ?)'
        );
        $insertLesson = $this->db->prepare(
            'INSERT INTO lessons (course_id, section_id, position, slug, title, content, content_hash) VALUES (?, ?, ?, ?, ?, ?, ?)'
        );

        $lessonPosition = 0;
        foreach ($sections as $i => $section) {
            $insertSection->bindValue(1, $courseId, PDO::PARAM_INT);
            $insertSection->bindValue(2, $i + 1, PDO::PARAM_INT);
            $insertSection->bindValue(3, $section['title']);
            $insertSection->bindValue(4, $section['description']);
            $insertSection->execute();
            $sectionId = (int) $this->db->lastInsertId();

            foreach ($section['lessons'] as $lesson) {
                $insertLesson->bindValue(1, $courseId, PDO::PARAM_INT);
                $insertLesson->bindValue(2, $sectionId, PDO::PARAM_INT);
                $insertLesson->bindValue(3, ++$lessonPosition, PDO::PARAM_INT);
                $insertLesson->bindValue(4, $lesson['slug']);
                $insertLesson->bindValue(5, $lesson['title']);
                $insertLesson->bindValue(6, $lesson['content']);
                $insertLesson->bindValue(7, hash('sha256', $lesson['content']));
                $insertLesson->execute();
            }
        }
    }

    /**
     * The validated file in exactly the shape CourseStore::export() returns,
     * with titles trimmed and unknown keys dropped.
     *
     * @param array<string,mixed> $data
     * @return array{format:int,slug:string,title:string,description:string,sections:list<array{title:string,description:string,lessons:list<array{slug:string,title:string,content:string}>}>}
     */
    private static function normalize(array $data): array
    {
        return [
            'format' => self::FORMAT,
            'slug' => $data['slug'],
            'title' => trim($data['title']),
            'description' => trim((string) ($data['description'] ?? '')),
            'sections' => array_map(static fn (array $s): array => [
                'title' => trim($s['title']),
                'description' => trim((string) ($s['description'] ?? '')),
                'lessons' => array_map(static fn (array $l): array => [
                    'slug' => $l['slug'],
                    'title' => trim($l['title']),
                    'content' => $l['content'],
                ], $s['lessons']),
            ], $data['sections']),
        ];
    }

    /** A decoded JSON object: an array with string keys (`{}` decodes to an empty array). */
    private static function isObject(mixed $value): bool
    {
        return is_array($value) && ($value === [] || !array_is_list($value));
    }

    /** @param list<string> $problems */
    private static function checkTitle(mixed $title, string $at, array &$problems): void
    {
        if (!is_string($title) || trim($title) === '' || !mb_check_encoding($title, 'UTF-8')) {
            $problems[] = "$at: must be non-empty text.";
        } elseif (mb_strlen(trim($title)) > self::MAX_TITLE) {
            $problems[] = "$at: must be at most " . self::MAX_TITLE . ' characters.';
        } elseif (preg_match('/\p{Cc}/u', $title) === 1) {
            $problems[] = "$at: must be one line, without control characters.";
        }
    }

    /** @param list<string> $problems */
    private static function checkDescription(mixed $description, string $at, array &$problems): void
    {
        if (!is_string($description) || !mb_check_encoding($description, 'UTF-8')) {
            $problems[] = "$at: must be text.";
        } elseif (mb_strlen(trim($description)) > self::MAX_DESCRIPTION) {
            $problems[] = "$at: must be at most " . self::MAX_DESCRIPTION . ' characters.';
        }
    }
}
