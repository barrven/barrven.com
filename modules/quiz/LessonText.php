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
    private const HEADING = '~<h([1-6])>(.*?)</h\1>~s';   // as html() leaves them

    /** @param array<string,array<string,mixed>> $images the course's pictures, from CourseImages::forCourse(); `$owner` adds links to change them */
    public static function html(string $content, string $course = '', array $images = [], bool $owner = false): string
    {
        $html = (new Markdown())->convert($content);

        // Safe on the finished HTML: the source's own "<" and quotes are escaped in it.
        $html = (string) preg_replace('/<h([1-6]) id="[^"]*">/', '<h$1>', $html);
        $html = (string) preg_replace_callback(
            '/<img src="([^"]*)" alt="([^"]*)"[^>]*>/',
            static function (array $m) use ($course, $images, $owner): string {
                $image = str_starts_with($m[1], 'image/') ? ($images[substr($m[1], 6)] ?? null) : null;

                return $image === null ? '<span class="muted">[Image: ' . $m[2] . ']</span>' : self::picture($image, $course, $owner);
            },
            $html
        );

        return str_replace("<br>\n", '<br>', $html);   // .quiz-study-text shows the line breaks that are left
    }

    /**
     * The parts of a lesson a reader can put a note on (D31), from html()'s output: the text of each heading,
     * numbered when the lesson repeats it. A part is named by its words, so notes stay put when the text is edited.
     *
     * @return list<string>
     */
    public static function parts(string $html): array
    {
        preg_match_all(self::HEADING, $html, $m);
        $parts = [];
        foreach ($m[2] as $heading) {
            $text = mb_substr(trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($heading), ENT_QUOTES, 'UTF-8'))), 0, 200);
            $text = $text === '' ? 'Untitled' : $text;
            $part = $text;
            for ($n = 2; in_array($part, $parts, true); $n++) {
                $part = "$text ($n)";
            }
            $parts[] = $part;
        }

        return $parts;
    }

    /** The id of a part's heading: a hash, so a heading still can't choose its own id. */
    public static function partId(string $part): string
    {
        return 'part-' . substr(hash('sha256', $part), 0, 12);
    }

    /**
     * html()'s output with a note box under each heading, and one for the whole lesson on top (`''`). Notes whose
     * heading has gone are at the end, so they can still be read and removed.
     *
     * @param array<string,string> $notes part => note
     */
    public static function withNotes(string $html, array $notes): string
    {
        $parts = self::parts($html);
        $at = 0;
        $out = (string) preg_replace_callback(self::HEADING, static function (array $m) use ($parts, &$at, $notes): string {
            $part = $parts[$at++];

            return "<h$m[1] id=\"" . self::partId($part) . "\">$m[2]</h$m[1]>" . self::noteBox($part, $notes[$part] ?? '');
        }, $html);

        $lost = '';
        foreach ($notes as $part => $note) {
            $part = (string) $part;   // PHP makes a number-like key an int
            if ($part !== '' && !in_array($part, $parts, true)) {
                $lost .= '<p class="quiz-note-part" id="' . self::partId($part) . '">' . e($part) . '</p>' . self::noteBox($part, $note);
            }
        }

        return '<div id="' . self::partId('') . '">' . self::noteBox('', $notes[''] ?? '') . '</div>' . $out
            . ($lost === '' ? '' : '<section class="quiz-notes-lost"><p class="muted">Your notes on headings this lesson no longer has:</p>' . $lost . '</section>');
    }

    private static function noteBox(string $part, string $note): string
    {
        return '<div class="quiz-note' . ($note === '' ? ' quiz-note-empty' : '') . '" data-note="' . e($part) . '"><p class="quiz-note-text" data-note-text'
            . ($note === '' ? ' hidden' : '') . '>' . e($note) . '</p></div>';
    }

    /**
     * The text for a model, which can't see the pictures: each tag becomes its description. A "### References"
     * list at the end is left out, so questions aren't asked about it.
     */
    public static function forModel(string $content): string
    {
        $content = (string) preg_replace('/\n#{3,6}[ \t]+References[ \t]*\n(?:\s*(?:[-*+]|\d+[.)])[ \t][^\n]*(?:\n|$))+\s*$/Di', "\n", $content);

        return (string) preg_replace('/!\[([^\]]*)\]\(image\/[0-9a-f]+\)/', '[Picture: $1]', $content);
    }

    /** Spans, not a <figure>: the tag can sit inside a paragraph, where a <figure> isn't allowed. @param array<string,mixed> $image */
    private static function picture(array $image, string $course, bool $owner): string
    {
        $url = e(CourseImages::url($course, $image));
        $link = static fn (string $href, string $text): string => $href === '' ? e($text) : '<a href="' . e($href) . '" rel="nofollow noopener">' . e($text) . '</a>';
        $credit = array_filter([
            $image['credit'] === '' && $image['source'] === '' ? '' : $link($image['source'], $image['credit'] !== '' ? $image['credit'] : 'Source'),
            $image['license'] === '' ? '' : $link($image['license_url'], $image['license']),
            $image['page_id'] === null ? '' : 'via Wikimedia Commons',
        ]);
        $caption = trim(e($image['caption']) . ($credit === [] ? '' : ' <span class="quiz-picture-credit">' . implode(', ', $credit) . '</span>'));
        $change = $owner ? '<span class="quiz-picture-change"><a href="' . e(url('/quiz/edit/' . $course . '/pictures#picture-' . $image['id'])) . '">Replace or remove</a></span>' : '';

        return '<span class="quiz-picture"><a href="' . $url . '" title="Open the full-size picture">'
            . '<img src="' . $url . '" alt="' . e($image['alt']) . '" width="' . (int) $image['width'] . '" height="' . (int) $image['height'] . '" loading="lazy"></a>'
            . ($caption === '' ? '' : '<span class="quiz-picture-caption">' . $caption . '</span>') . $change . '</span>';
    }
}
