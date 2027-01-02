<?php

declare(strict_types=1);

namespace Modules\Quiz;

/**
 * Searches Wikimedia Commons for pictures a lesson may reuse, and downloads them (decisions.md D32).
 * Only public domain, CC0, CC BY and CC BY-SA files come back, each with what its credit must say.
 * Requests go from this server and carry the search words, never anything about a visitor.
 *
 * Commons often answers "too busy"; that, and any other passing failure, is a CommonsBusyException.
 */
final class Commons
{
    private const API = 'https://commons.wikimedia.org/w/api.php';
    private const HOSTS = ['commons.wikimedia.org', 'upload.wikimedia.org', 'thumb.wikimedia.org'];
    public const WIDTH = 1280;         // one of the sizes Wikimedia serves thumbnails in
    public const THUMB_WIDTH = 330;
    public const MIN_WIDTH = 400;
    public const MAX_QUERY = 120;
    /** Seconds to wait before each new try of a search that was turned away. */
    private const WAITS = [1.5, 3, 5];

    /** @var \Closure(string, int): array{status:int,body:string} */
    private \Closure $get;
    /** @var \Closure(float): void */
    private \Closure $sleep;

    /** Tests replace the HTTP request (url, most bytes) and the waiting. */
    public function __construct(?\Closure $get = null, ?\Closure $sleep = null)
    {
        $this->get = $get ?? self::request(...);
        $this->sleep = $sleep ?? static fn (float $seconds) => usleep((int) ($seconds * 1_000_000));
    }

    /**
     * @param float $until stop trying at this microtime(true)
     * @return list<array{page_id:int,title:string,description:string,author:string,license:string,license_url:string,source:string,url:string,thumb:string}> best first
     * @throws CommonsBusyException
     */
    public function search(string $query, float $until, int $limit = 8): array
    {
        $query = CourseWriter::line($query, self::MAX_QUERY);
        // Words only: Commons' search has operators, such as a colon or a leading minus.
        $query = CourseWriter::line(preg_replace('/[^\p{L}\p{N}\s\'-]+|(?<![\p{L}\p{N}])-+/u', ' ', $query), self::MAX_QUERY);
        if ($query === '') {
            return [];
        }

        return $this->files([
            'generator' => 'search', 'gsrnamespace' => '6', 'gsrlimit' => (string) ($limit * 2),
            'gsrsearch' => $query . ' filetype:bitmap|drawing',
        ], $until, $limit);
    }

    /**
     * One file by its page id, looked up again so that nothing about it is taken from the browser. Null when it can't be used.
     *
     * @return array<string,mixed>|null as in search()
     * @throws CommonsBusyException
     */
    public function file(int $pageId, float $until): ?array
    {
        return $this->files(['pageids' => (string) $pageId], $until, 1)[0] ?? null;
    }

    /** Download a picture from search() or file() to `$path`. @throws CommonsBusyException */
    public function download(string $url, string $path): void
    {
        file_put_contents($path, $this->fetch($url, CourseImages::MAX_BYTES));
    }

    /** A small picture as a data: URI, because the CSP blocks other sites' images; '' when it can't be had. */
    public function thumbnail(string $url): string
    {
        try {
            $body = $this->fetch($url, 300_000);
        } catch (CommonsBusyException) {
            return '';
        }
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($body);

        return in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true) ? "data:$mime;base64," . base64_encode($body) : '';
    }

    /**
     * @param array<string,string> $which
     * @return list<array<string,mixed>>
     */
    private function files(array $which, float $until, int $limit): array
    {
        $url = self::API . '?' . http_build_query($which + [
            'action' => 'query', 'format' => 'json', 'formatversion' => '2',
            'prop' => 'imageinfo', 'iiprop' => 'url|size|mime|extmetadata', 'iiurlwidth' => (string) self::WIDTH,
            'iiextmetadatafilter' => 'License|LicenseShortName|LicenseUrl|Artist|Attribution|ImageDescription|Restrictions',
            'iiextmetadatalanguage' => 'en',
        ]);

        for ($try = 0;; $try++) {
            try {
                $reply = json_decode($this->fetch($url, 3_000_000), true);
                // "Too busy" comes as a 200 with an error in it.
                if (!is_array($reply) || isset($reply['error'])) {
                    throw new CommonsBusyException((string) ($reply['error']['code'] ?? 'unreadable reply'));
                }
                break;
            } catch (CommonsBusyException $e) {
                $wait = self::WAITS[$try] ?? null;
                if ($wait === null || microtime(true) + $wait > $until) {
                    throw $e;
                }
                ($this->sleep)($wait);
            }
        }

        $pages = is_array($reply['query']['pages'] ?? null) ? $reply['query']['pages'] : [];
        usort($pages, static fn (array $a, array $b): int => ($a['index'] ?? 0) <=> ($b['index'] ?? 0));

        return array_slice(array_values(array_filter(array_map(self::usable(...), $pages))), 0, $limit);
    }

    /** @param array<string,mixed> $page @return array<string,mixed>|null null when its licence, kind or size won't do */
    private static function usable(array $page): ?array
    {
        $info = $page['imageinfo'][0] ?? null;
        if (!is_array($info) || !is_int($page['pageid'] ?? null)) {
            return null;
        }
        $meta = static fn (string $key, int $max): string => self::text($info['extmetadata'][$key]['value'] ?? '', $max);
        $code = strtolower($meta('License', 40));
        $vector = ($info['mime'] ?? '') === 'image/svg+xml';
        $url = (string) ($info['thumburl'] ?? '');
        if (preg_match('/^(pd|cc0|cc-by(-sa)?-\d)/', $code) !== 1
            || $meta('Restrictions', 40) !== ''        // trademarks, insignia, a living person's likeness
            || !str_starts_with((string) ($info['mime'] ?? ''), 'image/')
            || (!$vector && (int) ($info['width'] ?? 0) < self::MIN_WIDTH)
            || !self::allowed($url)) {
            return null;
        }

        $author = $meta('Attribution', 150) ?: $meta('Artist', 150);
        $licenseUrl = trim((string) ($info['extmetadata']['LicenseUrl']['value'] ?? ''));
        $title = self::text(preg_replace(['/^File:/', '/\.\w{2,5}$/'], '', (string) ($page['title'] ?? '')), 200);
        $thumb = (string) preg_replace('~/' . self::WIDTH . 'px-~', '/' . self::THUMB_WIDTH . 'px-', $url);

        return [
            'page_id' => $page['pageid'],
            'title' => $title,
            'description' => $meta('ImageDescription', 300),
            'author' => $author === '' ? 'Unknown author' : $author,
            'license' => str_starts_with($code, 'pd') ? 'Public domain' : ($meta('LicenseShortName', 40) ?: strtoupper($code)),
            'license_url' => preg_match('~^https?://creativecommons\.org/[\w./-]+$~', $licenseUrl) === 1 ? (string) preg_replace('~^http:~', 'https:', $licenseUrl) : '',
            'source' => 'https://commons.wikimedia.org/?curid=' . $page['pageid'],
            'url' => $url,
            'thumb' => $thumb,
        ];
    }

    /** The metadata is HTML: its text, on one line. */
    private static function text(mixed $html, int $max): string
    {
        $text = is_scalar($html) ? (string) $html : '';
        // Hidden machine-readable copies repeat what is shown ("Unknown authorUnknown author").
        $text = (string) preg_replace('~<(style|script)\b.*?</\1>~is', '', $text);
        $text = html_entity_decode(strip_tags((string) preg_replace('/<(br|p|div|li|tr)\b/i', ' $0', $text)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = CourseWriter::line($text, 2000);

        return CourseWriter::line((string) preg_replace('/^(.{4,})\1$/u', '$1', $text), $max);
    }

    private static function allowed(string $url): bool
    {
        $parts = parse_url($url);

        return is_array($parts) && ($parts['scheme'] ?? '') === 'https' && in_array($parts['host'] ?? '', self::HOSTS, true)
            && !isset($parts['port']) && !isset($parts['user']);
    }

    private function fetch(string $url, int $maxBytes): string
    {
        if (!self::allowed($url)) {
            throw new \RuntimeException('Not a Wikimedia address.');
        }
        $reply = ($this->get)($url, $maxBytes);
        if ($reply['status'] !== 200 || $reply['body'] === '') {
            throw new CommonsBusyException('HTTP ' . $reply['status']);
        }

        return $reply['body'];
    }

    /** @return array{status:int,body:string} */
    private static function request(string $url, int $maxBytes): array
    {
        $body = '';
        $curl = curl_init($url);
        // Wikimedia asks clients to say how to reach their owner; the owner decides what to give (QUIZ_COMMONS_CONTACT).
        $contact = CourseWriter::line((string) getenv('QUIZ_COMMONS_CONTACT'), 200);
        curl_setopt_array($curl, [
            CURLOPT_TIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_USERAGENT => 'LessonPictures/1.0' . ($contact === '' ? '' : " ($contact)"),
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$body, $maxBytes): int {
                $body .= $chunk;

                return strlen($body) > $maxBytes ? 0 : strlen($chunk);   // 0 stops the download
            },
        ]);
        $ok = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);

        return ['status' => $ok === true ? $status : 0, 'body' => $body];
    }
}
