<?php

declare(strict_types=1);

namespace Modules\Quiz;

/**
 * The prompt a course author copies into an AI chat of their own to get the text
 * for a new course in the format CourseBuilder reads (D24). Nothing is sent to a
 * model from here: the page fills in the title and description and the author
 * copies the result.
 *
 * data/coursePrompt.md is the text. Its `{{title}}` and `{{description}}` are left
 * in by template() for the page's script (course-prompt.js) to fill as the author
 * types; the limits are filled here from CourseBuilder so they never drift.
 */
final class CoursePrompt
{
    public const NO_DESCRIPTION = '(none given: work out the scope from the title)';

    /** The prompt with the limits filled in and `{{title}}` / `{{description}}` still to fill. */
    public static function template(): string
    {
        $text = (string) file_get_contents(__DIR__ . '/data/coursePrompt.md');

        return strtr($text, [
            '{{maxLessons}}' => (string) CourseBuilder::MAX_LESSONS,
            '{{maxLesson}}' => number_format(CourseBuilder::MAX_LESSON_CHARS),
            '{{maxTotal}}' => number_format(CourseBuilder::MAX_TOTAL_CHARS),
        ]);
    }

    /** The prompt for one course: what the page shows before its script runs (and without JS). */
    public static function render(string $title, string $description): string
    {
        return self::fill(self::template(), $title, $description);
    }

    /** The same filling as course-prompt.js: one line each, and a blank stays a visible gap. */
    public static function fill(string $template, string $title, string $description): string
    {
        $title = self::line($title);
        $description = self::line($description);

        return strtr($template, [
            '{{title}}' => $title === '' ? '(type the course title)' : $title,
            '{{description}}' => $description === '' ? self::NO_DESCRIPTION : $description,
        ]);
    }

    private static function line(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }
}
