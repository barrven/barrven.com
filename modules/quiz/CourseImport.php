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
    public const RESERVED = ['api', 'new', 'edit', 'generate', 'saved'];

    /** @var \Closure(): int */
    private \Closure $clock;

    /** @param \Closure|null $clock returns the current Unix time (tests pass a fake) */
    public function __construct(private readonly PDO $db, ?\Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): int => time();
    }

    /**
     * Everything wrong with a decoded seed file, as "path: problem" lines.
     * Empty when the file can be imported. `$reservedOk` accepts a reserved
     * slug, for `create()`, which never uses the slug as given.
     *
     * @return list<string>
     */
    public static function validate(mixed $data, bool $reservedOk = false): array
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
        } elseif (!$reservedOk && in_array($slug, self::RESERVED, true)) {
            $problems[] = "slug: \"$slug\" is reserved for a fixed route.";
        }
        self::checkTitle($data['title'] ?? null, 'title', $problems);
        self::checkDescription($data['description'] ?? '', 'description', $problems);

        if (!is_bool($data['readable'] ?? false)) {
            $problems[] = 'readable: must be true or false.';
        }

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
        // Off unless the file says so: a built-in course's text may not be ours to publish (D28).
        $readable = ($data['readable'] ?? false) === true ? 1 : 0;
        $summary = [
            'slug' => $course['slug'],
            'sections' => count($course['sections']),
            'lessons' => array_sum(array_map(static fn (array $s): int => count($s['lessons']), $course['sections'])),
        ];

        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $stmt = $this->db->prepare('SELECT course_id, owner_id, status, visibility, readable FROM courses WHERE slug = ?');
            $stmt->execute([$course['slug']]);
            $existing = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($existing !== false && $existing['owner_id'] !== null) {
                throw new \InvalidArgumentException("slug: \"{$course['slug']}\" belongs to a user's course; a seed file can't replace it.");
            }

            $unchanged = $existing !== false
                && $existing['status'] === 'published'
                && $existing['visibility'] === 'public'
                && (int) $existing['readable'] === $readable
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

            $flag = $this->db->prepare('UPDATE courses SET readable = ? WHERE course_id = ?');
            $flag->bindValue(1, $readable, PDO::PARAM_INT);
            $flag->bindValue(2, $courseId, PDO::PARAM_INT);
            $flag->execute();

            $this->replaceContent($courseId, $course['sections']);
            $this->db->exec('COMMIT');
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }

        return ['result' => $existing === false ? 'created' : 'updated'] + $summary;
    }

    /**
     * Store a new course that belongs to a signed-in user (D21), published at
     * once as private or public. The file's slug is only a starting point: the
     * first free one is used (`slug`, `slug-2`, ...), so a user can't take a
     * name or collide with a built-in course, and the count and the slug are
     * settled in one transaction. `$aiWritten` marks a course the site's model wrote (D29).
     *
     * @return array{result:'created',slug:string,sections:int,lessons:int}
     * @throws \InvalidArgumentException when the data is invalid or the user is at the course limit
     */
    public function create(int $ownerId, string $visibility, mixed $data, bool $aiWritten = false): array
    {
        if (!in_array($visibility, ['private', 'public'], true)) {
            throw new \InvalidArgumentException('visibility: must be private or public.');
        }
        $problems = self::validate($data, true);
        if ($problems !== []) {
            throw new \InvalidArgumentException(implode("\n", $problems));
        }
        $course = self::normalize($data);

        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $count = $this->db->prepare('SELECT COUNT(*) FROM courses WHERE owner_id = ?');
            $count->bindValue(1, $ownerId, PDO::PARAM_INT);
            $count->execute();
            if ((int) $count->fetchColumn() >= CourseStore::MAX_OWNED) {
                throw new \InvalidArgumentException('You already have ' . CourseStore::MAX_OWNED . ' courses, the most allowed. Delete one to make another.');
            }

            $taken = $this->db->prepare('SELECT 1 FROM courses WHERE slug = ?');
            $slug = $course['slug'];
            for ($n = 2; in_array($slug, self::RESERVED, true) || self::exists($taken, $slug); $n++) {
                $slug = rtrim(substr($course['slug'], 0, CourseStore::SLUG_MAX - strlen("-$n")), '-') . "-$n";
            }

            $now = ($this->clock)();
            $insert = $this->db->prepare(
                "INSERT INTO courses (slug, title, description, owner_id, status, visibility, created_at, updated_at, ai_written)
                 VALUES (?, ?, ?, ?, 'published', ?, ?, ?, ?)"
            );
            $insert->bindValue(1, $slug);
            $insert->bindValue(2, $course['title']);
            $insert->bindValue(3, $course['description']);
            $insert->bindValue(4, $ownerId, PDO::PARAM_INT);
            $insert->bindValue(5, $visibility);
            $insert->bindValue(6, $now, PDO::PARAM_INT);
            $insert->bindValue(7, $now, PDO::PARAM_INT);
            $insert->bindValue(8, $aiWritten ? 1 : 0, PDO::PARAM_INT);
            $insert->execute();

            $this->replaceContent((int) $this->db->lastInsertId(), $course['sections']);
            $this->db->exec('COMMIT');
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }

        return [
            'result' => 'created',
            'slug' => $slug,
            'sections' => count($course['sections']),
            'lessons' => array_sum(array_map(static fn (array $s): int => count($s['lessons']), $course['sections'])),
        ];
    }

    /**
     * Replace the title, description, sections and lessons of a course the account
     * owns (D22). The course's slug, owner, visibility and status stay as they are
     * (D15: a slug never changes). A lesson whose title is unchanged keeps its slug,
     * so its link and the visitors' saved stats still work; a renamed or new lesson
     * gets a fresh one. Returns null when the account has no such course (a built-in
     * course has no owner, so it never matches).
     *
     * @return array{result:'updated'|'unchanged',slug:string,sections:int,lessons:int}|null
     * @throws \InvalidArgumentException when the data is invalid
     */
    public function update(int $ownerId, string $slug, mixed $data): ?array
    {
        $problems = self::validate($data, true);
        if ($problems !== []) {
            throw new \InvalidArgumentException(implode("\n", $problems));
        }
        $course = self::normalize($data);

        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $find = $this->db->prepare('SELECT course_id FROM courses WHERE slug = :slug AND owner_id = :owner');
            $find->bindValue('slug', $slug);
            $find->bindValue('owner', $ownerId, PDO::PARAM_INT);
            $find->execute();
            $courseId = $find->fetchColumn();
            if ($courseId === false) {
                $this->db->exec('ROLLBACK');
                return null;
            }

            $current = (new CourseStore($this->db))->export($slug);
            $old = [];
            foreach ($current['sections'] ?? [] as $section) {
                foreach ($section['lessons'] as $lesson) {
                    $old[] = ['slug' => $lesson['slug'], 'title' => $lesson['title']];
                }
            }

            $course['slug'] = $slug;
            $course['sections'] = self::keepLessonSlugs($old, $course['sections']);
            $problems = self::validate($course, true);
            if ($problems !== []) {
                throw new \InvalidArgumentException(implode("\n", $problems));
            }

            $summary = [
                'slug' => $slug,
                'sections' => count($course['sections']),
                'lessons' => array_sum(array_map(static fn (array $s): int => count($s['lessons']), $course['sections'])),
            ];
            if ($current === $course) {
                $this->db->exec('COMMIT');
                return ['result' => 'unchanged'] + $summary;
            }

            $update = $this->db->prepare('UPDATE courses SET title = :title, description = :description, updated_at = :now WHERE course_id = :id');
            $update->bindValue('title', $course['title']);
            $update->bindValue('description', $course['description']);
            $update->bindValue('now', ($this->clock)(), PDO::PARAM_INT);
            $update->bindValue('id', (int) $courseId, PDO::PARAM_INT);
            $update->execute();

            $this->replaceContent((int) $courseId, $course['sections']);
            $this->db->exec('COMMIT');
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }

        return ['result' => 'updated'] + $summary;
    }

    /**
     * Give each lesson the slug of the old lesson with the same title (the first
     * unclaimed one, so repeated titles keep their order); every other lesson gets
     * the first free slug from its title (`title`, `title-2`, ...).
     *
     * @param list<array{slug:string,title:string}> $old the course's lessons before the edit, in order
     * @param list<array{title:string,description:string,lessons:list<array{slug:string,title:string,content:string}>}> $sections
     * @return list<array{title:string,description:string,lessons:list<array{slug:string,title:string,content:string}>}>
     */
    private static function keepLessonSlugs(array $old, array $sections): array
    {
        $taken = [];
        $matched = [];
        foreach ($sections as $i => $section) {
            foreach ($section['lessons'] as $j => $lesson) {
                foreach ($old as $k => $was) {
                    if ($was['title'] === $lesson['title']) {
                        $matched[$i][$j] = $was['slug'];
                        $taken[$was['slug']] = true;
                        unset($old[$k]);
                        break;
                    }
                }
            }
        }

        foreach ($sections as $i => $section) {
            foreach ($section['lessons'] as $j => $lesson) {
                if (!isset($matched[$i][$j])) {
                    $base = CourseBuilder::slugify($lesson['title']);
                    $slug = $base;
                    for ($n = 2; isset($taken[$slug]); $n++) {
                        $slug = rtrim(substr($base, 0, CourseStore::SLUG_MAX - strlen("-$n")), '-') . "-$n";
                    }
                    $taken[$slug] = true;
                    $matched[$i][$j] = $slug;
                }
                $sections[$i]['lessons'][$j]['slug'] = $matched[$i][$j];
            }
        }

        return $sections;
    }

    private static function exists(\PDOStatement $stmt, string $slug): bool
    {
        $stmt->execute([$slug]);

        return $stmt->fetchColumn() !== false;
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
