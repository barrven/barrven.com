<?php

declare(strict_types=1);

namespace Modules\Analytics;

/**
 * Where a visit came from. Only the referring site's host is kept, never the
 * full URL. Channels: campaign (has utm_ tags), search, social, ai, referral
 * (any other site) and direct (typed, bookmarked, or no referrer sent).
 */
final class Source
{
    /** regex on the normalised host => [display name, channel] */
    private const KNOWN = [
        '/(^|\.)google\.[a-z.]+$/' => ['Google', 'search'],
        '/(^|\.)bing\.com$/' => ['Bing', 'search'],
        '/(^|\.)duckduckgo\.com$/' => ['DuckDuckGo', 'search'],
        '/(^|\.)yahoo\.[a-z.]+$/' => ['Yahoo', 'search'],
        '/(^|\.)yandex\.[a-z.]+$/' => ['Yandex', 'search'],
        '/(^|\.)baidu\.com$/' => ['Baidu', 'search'],
        '/(^|\.)ecosia\.org$/' => ['Ecosia', 'search'],
        '/(^|\.)startpage\.com$/' => ['Startpage', 'search'],
        '/(^|\.)qwant\.com$/' => ['Qwant', 'search'],
        '/^search\.brave\.com$/' => ['Brave Search', 'search'],
        '/(^|\.)kagi\.com$/' => ['Kagi', 'search'],
        '/(^|\.)(chatgpt\.com|chat\.openai\.com)$/' => ['ChatGPT', 'ai'],
        '/(^|\.)perplexity\.ai$/' => ['Perplexity', 'ai'],
        '/(^|\.)claude\.ai$/' => ['Claude', 'ai'],
        '/^gemini\.google\.com$/' => ['Gemini', 'ai'],
        '/^copilot\.microsoft\.com$/' => ['Copilot', 'ai'],
        '/(^|\.)(facebook\.com|fb\.com|fb\.me)$/' => ['Facebook', 'social'],
        '/(^|\.)instagram\.com$/' => ['Instagram', 'social'],
        '/^(t\.co|twitter\.com|x\.com)$/' => ['X (Twitter)', 'social'],
        '/(^|\.)(linkedin\.com|lnkd\.in)$/' => ['LinkedIn', 'social'],
        '/(^|\.)reddit\.com$/' => ['Reddit', 'social'],
        '/^news\.ycombinator\.com$/' => ['Hacker News', 'social'],
        '/(^|\.)(youtube\.com|youtu\.be)$/' => ['YouTube', 'social'],
        '/(^|\.)tiktok\.com$/' => ['TikTok', 'social'],
        '/(^|\.)pinterest\.[a-z.]+$/' => ['Pinterest', 'social'],
        '/(^|\.)(bsky\.app|threads\.net|mastodon\.social|tumblr\.com)$/' => [null, 'social'],
        '/(^|\.)(discord\.com|discordapp\.com)$/' => ['Discord', 'social'],
        '/(^|\.)github\.com$/' => ['GitHub', 'referral'],
    ];

    /**
     * @param string $referrer   document.referrer from the browser
     * @param string $ownHost    this site's host, so internal navigation counts as direct
     * @return array{referrer: string, channel: string}
     */
    public static function classify(string $referrer, string $ownHost, bool $tagged): array
    {
        $host = self::host($referrer);
        $own = strtolower(preg_replace('/:\d+$/', '', $ownHost) ?? '');
        $own = preg_replace('/^www\./', '', $own) ?? $own;
        if ($host !== '' && ($host === $own || str_ends_with($host, '.' . $own))) {
            $host = '';
        }

        if ($tagged) {
            return ['referrer' => $host, 'channel' => 'campaign'];
        }
        if ($host === '') {
            return ['referrer' => '', 'channel' => 'direct'];
        }
        foreach (self::KNOWN as $pattern => [, $channel]) {
            if (preg_match($pattern, $host) === 1) {
                return ['referrer' => $host, 'channel' => $channel];
            }
        }

        return ['referrer' => $host, 'channel' => 'referral'];
    }

    /** "Google" for www.google.co.uk, the host itself for sites without a known name. */
    public static function name(string $host): string
    {
        foreach (self::KNOWN as $pattern => [$name]) {
            if ($name !== null && preg_match($pattern, $host) === 1) {
                return $name;
            }
        }

        return $host;
    }

    /** Lower-case host without www./m./l. style prefixes; '' if the URL has none. */
    public static function host(string $url): string
    {
        $host = parse_url(trim($url), PHP_URL_HOST);
        if (!is_string($host) || !preg_match('/^[a-z0-9.-]{1,253}$/i', $host)) {
            return '';
        }

        return preg_replace('/^(?:www|m|l|lm|out|old|mobile|amp)\./', '', strtolower($host)) ?? '';
    }
}
