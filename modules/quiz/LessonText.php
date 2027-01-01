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
 *  - an image becomes its description: the CSP blocks other sites' images anyway, and
 *    showing one would tell that site who is reading
 *  - a single line break is kept, because pasted notes often rely on it
 */
final class LessonText
{
    public static function html(string $content): string
    {
        $html = (new Markdown())->convert($content);

        // Safe on the finished HTML: the source's own "<" and quotes are escaped in it.
        $html = (string) preg_replace('/<h([1-6]) id="[^"]*">/', '<h$1>', $html);
        $html = (string) preg_replace('/<img src="[^"]*" alt="([^"]*)"[^>]*>/', '<span class="muted">[Image: $1]</span>', $html);

        return str_replace("<br>\n", '<br>', $html);   // .quiz-study-text shows the line breaks that are left
    }
}
