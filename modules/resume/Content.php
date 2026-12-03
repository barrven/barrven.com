<?php

declare(strict_types=1);

namespace Modules\Resume;

/**
 * Reads the resume content from JSON files in modules/resume/data/.
 * Edit the files (or, later, a CMS) to change what the page shows.
 */
final class Content
{
    /** @return list<array{title:string,rating:int,type:string,category:string,description:string}> */
    public static function skills(): array
    {
        return self::load('skills.json', 'skills');
    }

    /** @return list<array{title:string,company:string,location:string,start:string,end:?string,duties:list<string>,description:string}> */
    public static function experience(): array
    {
        return self::load('experience.json', 'experience');
    }

    /** Distinct values of a skill field, for the filter dropdowns. */
    public static function skillValues(string $field): array
    {
        $values = array_values(array_unique(array_column(self::skills(), $field)));
        sort($values);
        return $values;
    }

    /** "2022-09" => "Sep 2022". */
    public static function month(?string $ym): string
    {
        if ($ym === null || $ym === '') {
            return 'Present';
        }
        $d = \DateTimeImmutable::createFromFormat('!Y-m', $ym);
        return $d ? $d->format('M Y') : $ym;
    }

    /**
     * Escape text for HTML and turn http(s) URLs in it into links. Escaping
     * happens first, so nothing in the data can inject markup.
     */
    public static function linkify(string $text): string
    {
        $html = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return (string) preg_replace_callback(
            '~https?://[^\s<]+~i',
            static function (array $m): string {
                $url = $m[0];
                $trail = '';
                // Keep sentence punctuation outside the link.
                if (preg_match('~[.,;:!?)]+$~', $url, $t)) {
                    $trail = $t[0];
                    $url = substr($url, 0, -strlen($trail));
                }
                return '<a href="' . $url . '" target="_blank" rel="noopener noreferrer">' . $url . '</a>' . $trail;
            },
            $html
        );
    }

    private static function load(string $file, string $key): array
    {
        $path = __DIR__ . '/data/' . $file;
        $data = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        return is_array($data[$key] ?? null) ? $data[$key] : [];
    }
}
