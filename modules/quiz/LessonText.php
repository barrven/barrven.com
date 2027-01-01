<?php

declare(strict_types=1);

namespace Modules\Quiz;

use Core\Markdown;

/**
 * A lesson's Markdown as HTML for its study page (decisions.md D28). The text is a
 * visitor's own, so beyond Core\Markdown's escaping:
 *
 *  - headings lose their ids: a heading could otherwise take an id that a site script
 *    looks up (the contact dialog's, say) and break the page for everyone who opens it
 *  - `![...](image/<id>)` shows that picture of this course (D30). Any other image becomes
 *    its description: the CSP blocks other sites' images anyway, and showing one would
 *    tell that site who is reading
 *  - a single line break is kept, because pasted notes often rely on it
 */
final class LessonText
{
    /** @param array<string,array<string,mixed>> $images the course's pictures, from CourseImages::forCourse() */
    public static function html(string $content, string $course = '', array $images = []): string
    {
        $html = (new Markdown())->convert($content);

        // Safe on the finished HTML: the source's own "<" and quotes are escaped in it.
        $html = (string) preg_replace('/<h([1-6]) id="[^"]*">/', '<h$1>', $html);
        $html = (string) preg_replace_callback(
            '/<img src="([^"]*)" alt="([^"]*)"[^>]*>/',
            static function (array $m) use ($course, $images): string {
                $image = str_starts_with($m[1], 'image/') ? ($images[substr($m[1], 6)] ?? null) : null;

                return $image === null ? '<span class="muted">[Image: ' . $m[2] . ']</span>' : self::picture($image, $course);
            },
            $html
        );

        return str_replace("<br>\n", '<br>', $html);   // .quiz-study-text shows the line breaks that are left
    }

    /** The text for a model, which can't see the pictures: each tag becomes its description. */
    public static function forModel(string $content): string
    {
        return (string) preg_replace('/!\[([^\]]*)\]\(image\/[0-9a-f]+\)/', '[Picture: $1]', $content);
    }

    /** Spans, not a <figure>: the tag can sit inside a paragraph, where a <figure> isn't allowed. @param array<string,mixed> $image */
    private static function picture(array $image, string $course): string
    {
        $url = e(CourseImages::url($course, (string) $image['id']));
        $credit = e($image['credit'] !== '' ? $image['credit'] : ($image['source'] !== '' ? 'Source' : ''));
        if ($image['source'] !== '') {
            $credit = '<a href="' . e($image['source']) . '" rel="nofollow noopener">' . $credit . '</a>';
        }
        $caption = e($image['caption']) . ($credit === '' ? '' : ' <span class="quiz-picture-credit">' . $credit . '</span>');

        return '<span class="quiz-picture"><a href="' . $url . '" title="Open the full-size picture">'
            . '<img src="' . $url . '" alt="' . e($image['alt']) . '" width="' . (int) $image['width'] . '" height="' . (int) $image['height'] . '" loading="lazy"></a>'
            . ($caption === '' ? '' : '<span class="quiz-picture-caption">' . $caption . '</span>') . '</span>';
    }
}
