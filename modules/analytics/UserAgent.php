<?php

declare(strict_types=1);

namespace Modules\Analytics;

/**
 * Coarse browser / OS / device from a User-Agent string, plus bot detection.
 * Only these labels are stored, never the User-Agent itself.
 */
final class UserAgent
{
    /** Crawlers, link previewers, monitors, headless browsers and HTTP libraries. */
    private const BOT = '~bot\b|bot[/;)]|crawl|spider|slurp|scrap|preview|monitor|uptime|headless|phantom|selenium|puppeteer|playwright'
        . '|lighthouse|pagespeed|gtmetrix|facebookexternalhit|embedly|whatsapp|telegram|discord|skype|slack|bitly|curl|wget'
        . '|python|httpclient|okhttp|java/|go-http|axios|node-fetch|undici|libwww|ruby|perl|php/|feedfetcher|rss|archive\.org|^mozilla/5\.0$~i';

    public static function isBot(string $ua): bool
    {
        return trim($ua) === '' || preg_match(self::BOT, $ua) === 1;
    }

    /**
     * @param bool $touch     the browser reported a touch screen (iPads claim to be Macs)
     * @param int  $screen    screen width in CSS pixels, 0 if unknown
     * @return array{browser: string, os: string, device: string}
     */
    public static function parse(string $ua, bool $touch = false, int $screen = 0): array
    {
        $mac = str_contains($ua, 'Macintosh');

        $os = match (true) {
            (bool) preg_match('/iPhone|iPad|iPod/', $ua), $mac && $touch => 'iOS',
            str_contains($ua, 'Android') => 'Android',
            str_contains($ua, 'Windows') => 'Windows',
            str_contains($ua, 'CrOS') => 'ChromeOS',
            $mac => 'macOS',
            str_contains($ua, 'Linux') => 'Linux',
            default => 'Other',
        };

        $browser = match (true) {
            (bool) preg_match('/FBAN|FBAV/', $ua) => 'Facebook app',
            str_contains($ua, 'Instagram') => 'Instagram app',
            str_contains($ua, 'Edg') && (bool) preg_match('~Edg(e|A|iOS)?/~', $ua) => 'Edge',
            (bool) preg_match('~OPR/|Opera~', $ua) => 'Opera',
            str_contains($ua, 'SamsungBrowser') => 'Samsung Internet',
            (bool) preg_match('~Firefox/|FxiOS~', $ua) => 'Firefox',
            (bool) preg_match('~Chrome/|CriOS~', $ua) => 'Chrome',
            str_contains($ua, 'Safari') => 'Safari',
            default => 'Other',
        };

        $device = match (true) {
            (bool) preg_match('/iPad|Tablet|Kindle|Silk|PlayBook/', $ua), $mac && $touch,
            str_contains($ua, 'Android') && !str_contains($ua, 'Mobile') => 'tablet',
            (bool) preg_match('/Mobi|iPhone|iPod|Windows Phone/', $ua) => 'mobile',
            $screen > 0 && $screen < 768 => 'mobile',
            default => 'desktop',
        };

        return ['browser' => $browser, 'os' => $os, 'device' => $device];
    }
}
