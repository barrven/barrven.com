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
    public static function skills(string $resume = 'it'): array
    {
        return self::forResume(self::load('skills.json', 'skills'), $resume);
    }

    /** @return list<array{title:string,company:string,location:string,start:string,end:?string,duties:list<string>,description:string}> */
    public static function experience(string $resume = 'it'): array
    {
        return self::forResume(self::load('experience.json', 'experience'), $resume);
    }

    /**
     * Summary, certifications and education for one resume version (data/profile.json).
     *
     * @return array<string,mixed> summary, projects, certifications, education, plus optional music sections
     */
    public static function profile(string $resume = 'it'): array
    {
        $p = self::load('profile.json', $resume);
        return $p + ['summary' => '', 'certifications' => [], 'projects' => [], 'education' => []];
    }

    /**
     * Resolve a skill's links into display data. In skills.json:
     *   "jobs":       list of job ids (experience.json "id")
     *   "paragraphs": list of {"job": <job id>, "duty": <0-based index into that job's duties>}
     *   "keywords":   list of strings (for the later automatic match search)
     * Unknown ids / indexes are dropped silently.
     *
     * @return array{jobs:list<array{id:string,title:string,company:string}>,paragraphs:list<array{job:string,title:string,text:string}>,keywords:list<string>}
     */
    public static function skillLinks(array $skill): array
    {
        $byId = [];
        foreach (self::load('experience.json', 'experience') as $job) {
            if (isset($job['id'])) {
                $byId[$job['id']] = $job;
            }
        }

        $jobs = [];
        foreach ($skill['jobs'] ?? [] as $id) {
            if (isset($byId[$id])) {
                $jobs[] = ['id' => $id, 'title' => $byId[$id]['title'], 'company' => $byId[$id]['company']];
            }
        }

        $paragraphs = [];
        foreach ($skill['paragraphs'] ?? [] as $ref) {
            $job = $byId[$ref['job'] ?? ''] ?? null;
            $text = $job['duties'][$ref['duty'] ?? -1] ?? null;
            if ($job !== null && $text !== null) {
                $paragraphs[] = ['job' => $ref['job'], 'title' => $job['title'], 'text' => $text];
            }
        }

        return ['jobs' => $jobs, 'paragraphs' => $paragraphs, 'keywords' => array_values($skill['keywords'] ?? [])];
    }

    /** Keep entries whose "resume" list includes this version. */
    private static function forResume(array $items, string $resume): array
    {
        return array_values(array_filter($items, static fn (array $i): bool => in_array($resume, $i['resume'] ?? [], true)));
    }

    /** Distinct values of a skill field, for the filter dropdowns. */
    public static function skillValues(string $field, string $resume = 'it'): array
    {
        $values = array_values(array_unique(array_column(self::skills($resume), $field)));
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
