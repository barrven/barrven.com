<?php

declare(strict_types=1);

namespace Modules\Quiz;

/**
 * Turns pasted text into a course in the seed file format (decisions.md D14,
 * D21). No model is involved: the structure comes from Markdown headings the
 * author wrote, and the lesson text is exactly what they pasted.
 *
 *   # Section title        starts a section
 *   ## Lesson title        starts a lesson (its text runs to the next heading)
 *
 * Headings inside ``` code fences are ordinary text. With no headings the whole
 * text is one lesson. A `##` before any `#` goes in a section named after the
 * course, and a `#` with text but no `##` under it becomes one lesson named
 * after the section. Text before the first heading is refused, not dropped.
 */
final class CourseBuilder
{
    public const MAX_LESSON_CHARS = 20000;   // every question re-sends the whole lesson
    public const MAX_TOTAL_CHARS = 200000;
    public const MAX_LESSONS = 100;

    /**
     * @return array{format:int,slug:string,title:string,description:string,sections:list<array{title:string,description:string,lessons:list<array{slug:string,title:string,content:string}>}>}
     * @throws \InvalidArgumentException with one problem per line
     */
    public static function build(string $title, string $description, string $text): array
    {
        $title = trim($title);
        $text = self::clean($text);
        $problems = [];
        if ($title === '') {
            $problems[] = 'Give the course a title.';
        }
        if (trim($text) === '') {
            $problems[] = 'Paste the text to make lessons from, or attach a file.';
        }
        if ($problems !== []) {
            throw new \InvalidArgumentException(implode("\n", $problems));
        }
        if (mb_strlen($text) > self::MAX_TOTAL_CHARS) {
            throw new \InvalidArgumentException('The text is too long: at most ' . number_format(self::MAX_TOTAL_CHARS) . ' characters in total.');
        }

        $sections = self::split($text, $title, $problems);
        $lessons = array_sum(array_map(static fn (array $s): int => count($s['lessons']), $sections));
        if ($lessons > self::MAX_LESSONS) {
            $problems[] = "That makes $lessons lessons; the most is " . self::MAX_LESSONS . '.';
        }
        if ($problems !== []) {
            throw new \InvalidArgumentException(implode("\n", $problems));
        }

        $course = [
            'format' => CourseImport::FORMAT,
            'slug' => self::slugify($title),
            'title' => $title,
            'description' => trim($description),
            'sections' => $sections,
        ];
        // The slug is only a starting point: create() takes the first free one and update() keeps the
        // course's own, so a title like "New" or "Edit" is fine.
        $problems = CourseImport::validate($course, true);
        if ($problems !== []) {
            throw new \InvalidArgumentException(implode("\n", $problems));
        }

        return $course;
    }

    /**
     * A stored course as the text it came from, so it can be edited and built
     * again (the inverse of build(): the same sections, lessons and text). A course
     * made from text with no headings (one section and one lesson, both named
     * after the course) comes back as just that text.
     *
     * @param array{title:string,sections:list<array{title:string,lessons:list<array{title:string,content:string}>}>} $course
     */
    public static function toText(array $course): string
    {
        $sections = $course['sections'];
        if (count($sections) === 1 && count($sections[0]['lessons']) === 1
            && $sections[0]['title'] === $course['title'] && $sections[0]['lessons'][0]['title'] === $course['title']) {
            return $sections[0]['lessons'][0]['content'];
        }

        $parts = [];
        foreach ($sections as $section) {
            $parts[] = '# ' . $section['title'];
            foreach ($section['lessons'] as $lesson) {
                $parts[] = '## ' . $lesson['title'];
                $parts[] = $lesson['content'];
            }
        }

        return implode("\n\n", $parts) . "\n";
    }

    /** Lowercase a-z0-9 words joined by hyphens, at most SLUG_MAX characters; "course" when nothing is left. */
    public static function slugify(string $title): string
    {
        $ascii = function_exists('transliterator_transliterate')
            ? (string) transliterator_transliterate('Any-Latin; Latin-ASCII', $title)
            : $title;
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower(str_replace('+', ' plus ', $ascii))), '-');
        $slug = rtrim(substr($slug, 0, CourseStore::SLUG_MAX), '-');

        return $slug === '' ? 'course' : $slug;
    }

    /** UTF-8 (invalid bytes dropped), LF line endings, no control characters except tab and newline, no zero-width or bidi controls. */
    private static function clean(string $text): string
    {
        $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = (string) preg_replace('/[^\P{Cc}\t\n]/u', '', $text);
        $text = (string) preg_replace('/[\x{200B}\x{2060}\x{FEFF}\x{00AD}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{E0000}-\x{E007F}]/u', '', $text);

        return class_exists(\Normalizer::class) ? (string) \Normalizer::normalize($text, \Normalizer::FORM_C) : $text;
    }

    /**
     * @param list<string> $problems
     * @return list<array{title:string,description:string,lessons:list<array{slug:string,title:string,content:string}>}>
     */
    private static function split(string $text, string $courseTitle, array &$problems): array
    {
        /** @var list<array{title:string,lessons:list<array{title:string,lines:list<string>}>,lines:list<string>}> $sections */
        $sections = [];
        $lead = [];
        $fenced = false;

        foreach (explode("\n", $text) as $line) {
            if (preg_match('/^\s*(```|~~~)/', $line) === 1) {
                $fenced = !$fenced;
            }
            if (!$fenced && preg_match('/^(#{1,2})[ \t]+(.+?)(?:[ \t]+#+)?[ \t]*$/', $line, $m) === 1) {   // closing #s need a space, so "C#" keeps its own
                if ($m[1] === '#') {
                    $sections[] = ['title' => $m[2], 'lessons' => [], 'lines' => []];
                } else {
                    if ($sections === []) {
                        $sections[] = ['title' => $courseTitle, 'lessons' => [], 'lines' => []];
                    }
                    $sections[array_key_last($sections)]['lessons'][] = ['title' => $m[2], 'lines' => []];
                }
                continue;
            }

            if ($sections === []) {
                $lead[] = $line;
            } else {
                $s = array_key_last($sections);
                if ($sections[$s]['lessons'] === []) {
                    $sections[$s]['lines'][] = $line;
                } else {
                    $sections[$s]['lessons'][array_key_last($sections[$s]['lessons'])]['lines'][] = $line;
                }
            }
        }

        $leadText = trim(implode("\n", $lead));
        $used = [];
        if ($sections === []) {
            return [['title' => $courseTitle, 'description' => '', 'lessons' => [self::lesson($courseTitle, $leadText, $used, $problems)]]];
        }
        if ($leadText !== '') {
            $problems[] = 'There is text before the first heading. Start with "# Section" or "## Lesson", or remove it.';
        }

        $out = [];
        foreach ($sections as $section) {
            $lessons = [];
            $intro = trim(implode("\n", $section['lines']));
            if ($section['lessons'] === []) {
                // "# Title" with text and no "##": the section is a single lesson.
                $lessons[] = self::lesson($section['title'], $intro, $used, $problems);
            } else {
                if ($intro !== '') {
                    $problems[] = "Section \"{$section['title']}\" has text before its first lesson. Put it under a \"## Lesson\" heading.";
                }
                foreach ($section['lessons'] as $lesson) {
                    $lessons[] = self::lesson($lesson['title'], trim(implode("\n", $lesson['lines'])), $used, $problems);
                }
            }
            $out[] = ['title' => $section['title'], 'description' => '', 'lessons' => $lessons];
        }

        return $out;
    }

    /**
     * @param array<string,true> $used lesson slugs already taken in the course (lesson slugs are unique per course)
     * @param list<string> $problems
     * @return array{slug:string,title:string,content:string}
     */
    private static function lesson(string $title, string $content, array &$used, array &$problems): array
    {
        if ($content === '') {
            $problems[] = "Lesson \"$title\" has no text.";
        } elseif (mb_strlen($content) > self::MAX_LESSON_CHARS) {
            $problems[] = "Lesson \"$title\" is too long: at most " . number_format(self::MAX_LESSON_CHARS) . ' characters.';
        }

        $base = self::slugify($title);
        $slug = $base;
        for ($n = 2; isset($used[$slug]); $n++) {
            $slug = rtrim(substr($base, 0, CourseStore::SLUG_MAX - strlen("-$n")), '-') . "-$n";
        }
        $used[$slug] = true;

        return ['slug' => $slug, 'title' => $title, 'content' => $content];
    }
}
