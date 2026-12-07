<?php

declare(strict_types=1);

namespace Core;

/**
 * A small, dependency-free Markdown to HTML converter.
 *
 * Safe by construction: all text is HTML-escaped (raw HTML in the source is
 * shown literally, never passed through) and link/image URLs are limited to
 * http, https, mailto and relative paths. That makes it fine for content a
 * CMS user edits.
 *
 * Supported: headings (# style, with ids), paragraphs, **bold**, *italic*,
 * ~~strikethrough~~, `code`, fenced code blocks (```lang), blockquotes,
 * ordered/unordered/nested/task lists, tables with alignment, horizontal
 * rules, links, images, <autolinks>, bare URLs, hard line breaks and
 * backslash escapes.
 *
 * Fenced code blocks that name a language go through the code highlighter
 * (Core\Highlighter by default), which adds semantic tok-* spans. Languages it
 * doesn't know, and blocks with no language, stay plain escaped text. Pass
 * null to turn highlighting off.
 *
 *   $md = new Markdown();
 *   $html = $md->convert($source);
 *   $md->headings();   // [['level' => 2, 'id' => 'intro', 'text' => 'Intro'], ...]
 */
final class Markdown
{
    public function __construct(private readonly ?Highlighter $highlighter = new Highlighter())
    {
    }

    /** @var list<array{level:int,id:string,text:string}> */
    private array $headings = [];

    /** @var array<string, int> */
    private array $usedIds = [];

    /** @var list<string> Finished inline HTML fragments, referenced by placeholder. */
    private array $stash = [];

    public function convert(string $markdown): string
    {
        $this->headings = [];
        $this->usedIds = [];
        $this->stash = [];

        $markdown = str_replace(["\r\n", "\r", "\0"], ["\n", "\n", ''], $markdown);
        $markdown = str_replace("\t", '    ', $markdown);

        return $this->blocks(explode("\n", $markdown));
    }

    /** @return list<array{level:int,id:string,text:string}> */
    public function headings(): array
    {
        return $this->headings;
    }

    /** Plain text of some Markdown, for excerpts and search. */
    public static function plainText(string $markdown): string
    {
        $html = (new self(null))->convert($markdown); // no highlighting: the tags are stripped anyway
        $text = html_entity_decode(strip_tags(str_replace(['</p>', '</li>', '<br>'], ' ', $html)), ENT_QUOTES, 'UTF-8');

        return trim((string) preg_replace('/\s+/', ' ', $text));
    }

    // ---------------------------------------------------------------- blocks

    /** @param list<string> $lines */
    private function blocks(array $lines, bool $tight = false): string
    {
        $out = '';
        $n = count($lines);
        $i = 0;

        while ($i < $n) {
            $line = $lines[$i];

            if (trim($line) === '') {
                $i++;
                continue;
            }

            // Fenced code block
            if (preg_match('/^ {0,3}(`{3,}|~{3,})\s*([\w+#.-]*)[^`]*$/', $line, $m)) {
                $fence = $m[1];
                $lang = $m[2];
                $code = [];
                $i++;
                while ($i < $n && !preg_match('/^ {0,3}' . preg_quote($fence[0], '/') . '{' . strlen($fence) . ',}\s*$/', $lines[$i])) {
                    $code[] = $lines[$i];
                    $i++;
                }
                $i++; // closing fence
                $out .= $this->codeBlock(implode("\n", $code), $lang);
                continue;
            }

            // ATX heading
            if (preg_match('/^ {0,3}(#{1,6})\s+(.*?)(?:\s+#+)?\s*$/', $line, $m)) {
                $out .= $this->heading(strlen($m[1]), $m[2]);
                $i++;
                continue;
            }

            // Horizontal rule
            if ($this->isRule($line)) {
                $out .= "<hr>\n";
                $i++;
                continue;
            }

            // Blockquote
            if (preg_match('/^ {0,3}>/', $line)) {
                $quote = [];
                while ($i < $n && preg_match('/^ {0,3}>( ?)(.*)$/', $lines[$i], $m)) {
                    $quote[] = $m[2];
                    $i++;
                }
                $out .= "<blockquote>\n" . $this->blocks($quote) . "</blockquote>\n";
                continue;
            }

            // List
            if ($this->isListStart($line)) {
                $out .= $this->parseList($lines, $i);
                continue;
            }

            // Table: a row of cells followed by a separator row
            if ($i + 1 < $n && str_contains($line, '|') && $this->isTableSeparator($lines[$i + 1])) {
                $out .= $this->parseTable($lines, $i);
                continue;
            }

            // Paragraph: runs until a blank line or the start of another block
            $para = [];
            while ($i < $n && trim($lines[$i]) !== '' && ($para === [] || !$this->startsBlock($lines, $i))) {
                $para[] = $lines[$i];
                $i++;
            }
            $para[count($para) - 1] = rtrim($para[count($para) - 1]);
            $text = $this->inline(implode("\n", $para));
            $out .= $tight ? $text . "\n" : '<p>' . $text . "</p>\n";
        }

        return $out;
    }

    /** @param list<string> $lines */
    private function startsBlock(array $lines, int $i): bool
    {
        $line = $lines[$i];

        return (bool) preg_match('/^ {0,3}(`{3,}|~{3,})/', $line)
            || (bool) preg_match('/^ {0,3}#{1,6}\s/', $line)
            || preg_match('/^ {0,3}>/', $line) === 1
            || $this->isRule($line)
            || $this->isListStart($line)
            || (isset($lines[$i + 1]) && str_contains($line, '|') && $this->isTableSeparator($lines[$i + 1]));
    }

    private function isRule(string $line): bool
    {
        return preg_match('/^ {0,3}([-*_])(?:\s*\1){2,}\s*$/', $line) === 1;
    }

    private function isListStart(string $line): bool
    {
        return preg_match('/^\s*([-*+]|\d{1,9}[.)])\s+\S/', $line) === 1 && !$this->isRule($line);
    }

    private function codeBlock(string $code, string $lang): string
    {
        // The highlighter escapes all source text itself; null means "unknown language".
        $highlighted = $lang === '' ? null : $this->highlighter?->highlight($code, $lang);
        $escaped = $highlighted ?? htmlspecialchars($code, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        if ($lang === '') {
            return "<pre><code>$escaped</code></pre>\n";
        }

        $lang = htmlspecialchars($lang, ENT_QUOTES);

        return "<pre data-lang=\"$lang\"><code class=\"language-$lang\">$escaped</code></pre>\n";
    }

    private function heading(int $level, string $text): string
    {
        $html = $this->inline($text);
        $plain = html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8');

        $base = strtolower(trim((string) preg_replace('/[^a-z0-9]+/i', '-', $plain), '-'));
        $base = $base !== '' ? $base : 'section';
        $id = $base;
        for ($k = 2; isset($this->usedIds[$id]); $k++) {
            $id = $base . '-' . $k;
        }
        $this->usedIds[$id] = 1;

        if ($level >= 2 && $level <= 3) {
            $this->headings[] = ['level' => $level, 'id' => $id, 'text' => $plain];
        }

        return "<h$level id=\"$id\">$html</h$level>\n";
    }

    /** @param list<string> $lines */
    private function parseList(array $lines, int &$i): string
    {
        $n = count($lines);
        preg_match('/^(\s*)([-*+]|\d{1,9}[.)])\s+/', $lines[$i], $first);
        $indent = strlen($first[1]);
        $ordered = ctype_digit($first[2][0]);
        $start = $ordered ? (int) $first[2] : 1;
        $items = [];
        $loose = false;

        while ($i < $n) {
            if (!preg_match('/^(\s*)([-*+]|\d{1,9}[.)])\s+(.*)$/', $lines[$i], $m)
                || strlen($m[1]) !== $indent
                || ctype_digit($m[2][0]) !== $ordered
                || $this->isRule($lines[$i])) {
                break;
            }

            $contentIndent = $indent + strlen($m[2]) + 1;
            $item = [$m[3]];
            $i++;

            while ($i < $n) {
                $l = $lines[$i];

                if (trim($l) === '') {
                    $j = $i;
                    while ($j < $n && trim($lines[$j]) === '') {
                        $j++;
                    }
                    if ($j < $n && $this->indentOf($lines[$j]) > $indent) {
                        $item[] = '';
                        $i++;
                        continue;
                    }
                    if ($j < $n && $this->isListStart($lines[$j]) && $this->indentOf($lines[$j]) === $indent) {
                        $loose = true; // blank line between items
                    }
                    $i = $j;
                    break;
                }

                if ($this->indentOf($l) > $indent) {
                    $item[] = substr($l, min($this->indentOf($l), $contentIndent));
                    $i++;
                    continue;
                }

                // Lazy continuation of the item's paragraph.
                if (!$this->isListStart($l) && !$this->startsBlock($lines, $i) && end($item) !== '') {
                    $item[] = trim($l);
                    $i++;
                    continue;
                }
                break;
            }

            $items[] = $item;
        }

        $tag = $ordered ? 'ol' : 'ul';
        $attr = $ordered && $start !== 1 ? " start=\"$start\"" : '';
        $html = "<$tag$attr>\n";

        foreach ($items as $item) {
            $task = '';
            if (preg_match('/^\[([ xX])\]\s+(.*)$/s', $item[0], $t)) {
                $checked = strtolower($t[1]) === 'x' ? ' checked' : '';
                $task = "<input type=\"checkbox\" disabled$checked> ";
                $item[0] = $t[2];
            }
            $inner = rtrim($this->blocks($item, !$loose));
            $html .= '<li' . ($task !== '' ? ' class="task"' : '') . '>' . $task . $inner . "</li>\n";
        }

        return $html . "</$tag>\n";
    }

    private function indentOf(string $line): int
    {
        return strlen($line) - strlen(ltrim($line, ' '));
    }

    private function isTableSeparator(string $line): bool
    {
        return str_contains($line, '-')
            && preg_match('/^\s*\|?\s*:?-+:?\s*(\|\s*:?-+:?\s*)*\|?\s*$/', $line) === 1;
    }

    /** @return list<string> */
    private function splitRow(string $line): array
    {
        $line = trim($line);
        $line = preg_replace('/^\||(?<!\\\\)\|$/', '', $line) ?? $line;

        return array_map('trim', preg_split('/(?<!\\\\)\|/', $line) ?: []);
    }

    /** @param list<string> $lines */
    private function parseTable(array $lines, int &$i): string
    {
        $n = count($lines);
        $head = $this->splitRow($lines[$i]);
        $align = [];
        foreach ($this->splitRow($lines[$i + 1]) as $cell) {
            $left = str_starts_with($cell, ':');
            $right = str_ends_with($cell, ':');
            $align[] = $left && $right ? 'center' : ($right ? 'right' : ($left ? 'left' : ''));
        }
        $i += 2;

        $cell = function (string $tag, string $text, int $col) use ($align): string {
            $class = ($align[$col] ?? '') !== '' ? ' class="text-' . $align[$col] . '"' : '';
            return "<$tag$class>" . $this->inline($text) . "</$tag>";
        };

        $html = "<div class=\"table-wrap\"><table>\n<thead><tr>";
        foreach ($head as $c => $text) {
            $html .= $cell('th', $text, $c);
        }
        $html .= "</tr></thead>\n<tbody>\n";

        while ($i < $n && trim($lines[$i]) !== '' && str_contains($lines[$i], '|')) {
            $html .= '<tr>';
            foreach ($this->splitRow($lines[$i]) as $c => $text) {
                $html .= $cell('td', $text, $c);
            }
            $html .= "</tr>\n";
            $i++;
        }

        return $html . "</tbody>\n</table></div>\n";
    }

    // ---------------------------------------------------------------- inline

    private function inline(string $text): string
    {
        // 1. Code spans are set aside so nothing inside them is interpreted.
        $text = (string) preg_replace_callback(
            '/(`+)(?!`)(.+?)(?<!`)\1(?!`)/s',
            fn (array $m): string => $this->stash('<code>' . htmlspecialchars(trim($m[2]), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</code>'),
            $text
        );

        // 2. Escape everything else. Raw HTML never reaches the output.
        $text = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        // 3. Backslash escapes become numeric entities.
        $text = (string) preg_replace_callback(
            '/\\\\([\\\\`*_{}\[\]()#+\-.!|~>])/',
            static fn (array $m): string => '&#' . ord($m[1]) . ';',
            $text
        );

        // 4. Hard line breaks.
        $text = (string) preg_replace('/(?: {2,}|\\\\)\n/', "<br>\n", $text);

        return $this->restore($this->spans($text));
    }

    /** Images, links, autolinks, emphasis. Expects already-escaped text. */
    private function spans(string $text): string
    {
        // Images: ![alt](src "title")
        $text = (string) preg_replace_callback(
            '/!\[([^\]]*)\]\(\s*((?:[^()\s]|\([^()\s]*\))+)(?:\s+&quot;(.*?)&quot;)?\s*\)/',
            function (array $m): string {
                $title = isset($m[3]) && $m[3] !== '' ? ' title="' . $m[3] . '"' : '';
                return $this->stash('<img src="' . $this->safeUrl($m[2]) . '" alt="' . $m[1] . '"' . $title . ' loading="lazy">');
            },
            $text
        );

        // Links: [text](url "title")
        $text = (string) preg_replace_callback(
            '/\[([^\]]+)\]\(\s*((?:[^()\s]|\([^()\s]*\))+)(?:\s+&quot;(.*?)&quot;)?\s*\)/',
            fn (array $m): string => $this->stash($this->anchor($m[2], $this->spans($m[1]), $m[3] ?? '')),
            $text
        );

        // <https://autolinks>
        $text = (string) preg_replace_callback(
            '/&lt;((?:https?:\/\/|mailto:)[^\s<>]+?)&gt;/i',
            fn (array $m): string => $this->stash($this->anchor($m[1], $m[1], '')),
            $text
        );

        // Bare URLs
        $text = (string) preg_replace_callback(
            '~(?<![\w"=/])https?://[^\s<]+~i',
            function (array $m): string {
                $url = $m[0];
                $trail = '';
                if (preg_match('~(?:[.,;:!?)]|&quot;|&#39;)+$~', $url, $t)) {
                    $trail = $t[0];
                    $url = substr($url, 0, -strlen($trail));
                }
                return $this->stash($this->anchor($url, $url, '')) . $trail;
            },
            $text
        );

        // Emphasis
        $text = (string) preg_replace('/\*\*\*(?!\s)(.+?)(?<!\s)\*\*\*/s', '<strong><em>$1</em></strong>', $text);
        $text = (string) preg_replace('/\*\*(?!\s)(.+?)(?<!\s)\*\*/s', '<strong>$1</strong>', $text);
        $text = (string) preg_replace('/(?<!\w)__(?!\s)(.+?)(?<!\s)__(?!\w)/s', '<strong>$1</strong>', $text);
        $text = (string) preg_replace('/(?<![\w*])\*(?![\s*])(.+?)(?<![\s*])\*(?![\w*])/s', '<em>$1</em>', $text);
        $text = (string) preg_replace('/(?<![\w_])_(?![\s_])(.+?)(?<![\s_])_(?![\w_])/s', '<em>$1</em>', $text);
        $text = (string) preg_replace('/~~(?!\s)(.+?)(?<!\s)~~/s', '<del>$1</del>', $text);

        return $text;
    }

    private function anchor(string $escapedUrl, string $innerHtml, string $title): string
    {
        $href = $this->safeUrl($escapedUrl);
        $attrs = $title !== '' ? ' title="' . $title . '"' : '';
        if (preg_match('~^https?://~i', $href)) {
            $attrs .= ' target="_blank" rel="noopener noreferrer"';
        }

        return '<a href="' . $href . '"' . $attrs . '>' . $innerHtml . '</a>';
    }

    /**
     * Takes an HTML-escaped URL; returns it unchanged if it is http(s),
     * mailto or relative, otherwise "#".
     */
    private function safeUrl(string $escapedUrl): string
    {
        $raw = html_entity_decode($escapedUrl, ENT_QUOTES, 'UTF-8');
        $raw = (string) preg_replace('/[\x00-\x20\x7f]+/', '', $raw);

        if (preg_match('/^[a-z][a-z0-9+.\-]*:/i', $raw) && !preg_match('/^(https?|mailto):/i', $raw)) {
            return '#';
        }

        return $escapedUrl;
    }

    private function stash(string $html): string
    {
        $this->stash[] = $html;

        return "\0" . (count($this->stash) - 1) . "\0";
    }

    private function restore(string $text): string
    {
        while (str_contains($text, "\0")) {
            $text = (string) preg_replace_callback(
                '/\0(\d+)\0/',
                fn (array $m): string => $this->stash[(int) $m[1]] ?? '',
                $text
            );
        }

        return $text;
    }
}
