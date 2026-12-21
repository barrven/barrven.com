<?php

declare(strict_types=1);

namespace Modules\Analytics;

use Core\ClientIp;
use Core\Log;
use Core\Request;
use Core\Response;

/**
 * POST /visit: the beacon from public/assets/core/visit.js.
 *
 *   t=view   id, p (path), r (referrer), ti (title), w (screen width), tp (touch),
 *            us/um/uc (utm source/medium/campaign)
 *   t=leave  id, e (engaged milliseconds), s (max scroll percent)
 *
 * Always answers 204: a beacon reads nothing back, and refusing quietly tells a
 * spammer nothing. New views are skipped for bots, for a signed-in admin and
 * for IP addresses the owner excluded at /admin/ips (IpLabels).
 *
 * With consent (Core\Consent) a view is tied to the visitor id cookie and keeps
 * the IP address and user agent; without it, only the anonymous daily hash.
 */
final class Collector
{
    /** Paths never counted. */
    private const EXCLUDED = ['/admin', '/visit', '/consent'];

    public function collect(): Response
    {
        try {
            $this->record(time());
        } catch (\Throwable $e) {
            Log::error('Visit not recorded: ' . $e->getMessage(), 'analytics');
        }

        return new Response('', 204, ['Cache-Control' => 'no-store']);
    }

    private function record(int $now): void
    {
        $key = Request::post('id');
        if (preg_match('/^[a-f0-9]{24}$/', $key) !== 1) {
            return;
        }

        $store = new Store();
        $type = Request::post('t');

        // A leave only updates a view that was already accepted (its key is a
        // random value only that page knows), so it skips the checks below:
        // some browsers send unload beacons with different headers.
        if ($type === 'leave') {
            $store->recordLeave($key, (int) Request::post('e'), (int) Request::post('s'), $now);
            return;
        }

        $userAgent = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
        if ($type !== 'view' || isset($_SESSION['admin']) || UserAgent::isBot($userAgent)
            || ($path = self::path(Request::post('p'))) === null) {
            return;
        }

        $day = date('Y-m-d', $now);
        $ip = ClientIp::resolve($_SERVER);
        if ((new IpLabels())->isExcluded($ip)) {
            return;
        }
        $who = $store->visitorFor($ip, $userAgent, $now);

        $utm = [self::clean(Request::post('us'), 100), self::clean(Request::post('um'), 100), self::clean(Request::post('uc'), 100)];
        $source = Source::classify(Request::post('r'), (string) ($_SERVER['HTTP_HOST'] ?? ''), $utm !== ['', '', '']);
        $screen = max(0, min((int) Request::post('w'), 10000));
        $client = UserAgent::parse($userAgent, Request::post('tp') === '1', $screen);

        $store->recordView([
            'key' => $key,
            'visitor' => $who['visitor'],
            'client' => $store->clientHash($ip, $now),
            'consent' => $who['consent'],
            'ip' => $who['consent'] ? $ip : null,
            'user_agent' => $who['consent'] ? mb_substr($userAgent, 0, 500) : null,
            'day' => $day,
            'hour' => (int) date('G', $now),
            'ts' => $now,
            'path' => $path,
            'title' => self::title(Request::post('ti')),
            'referrer' => $source['referrer'],
            'channel' => $source['channel'],
            'utm_source' => strtolower($utm[0]),
            'utm_medium' => strtolower($utm[1]),
            'utm_campaign' => $utm[2],
            'country' => self::country($_SERVER),
            'browser' => $client['browser'],
            'os' => $client['os'],
            'device' => $client['device'],
            'screen' => $screen,
            'lang' => self::language((string) ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '')),
        ]);
    }

    /** A site path ("/blog/hello-world"), decoded and tidied; null if invalid or never counted. */
    public static function path(string $raw): ?string
    {
        if (!str_starts_with($raw, '/') || str_starts_with($raw, '//')) {
            return null; // the browser sends location.pathname; anything else is junk
        }
        $path = self::clean(rawurldecode(explode('?', strtok($raw, '#') ?: '/', 2)[0]), 200);
        // Browsers read "/\host" as "//host", and the dashboard links every path.
        if (!str_starts_with($path, '/') || str_starts_with($path, '//') || str_contains($path, '\\')) {
            return null;
        }
        $path = $path === '/' ? '/' : rtrim($path, '/');
        foreach (self::EXCLUDED as $prefix) {
            if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
                return null;
            }
        }

        return $path;
    }

    /** Page title without the " · barrven" suffix every page carries. */
    public static function title(string $raw): string
    {
        $title = self::clean($raw, 160);
        $suffix = ' · ' . APP_NAME;
        if (str_ends_with($title, $suffix)) {
            $title = substr($title, 0, -strlen($suffix));
        }

        return mb_substr(trim($title), 0, 120);
    }

    /**
     * Two-letter country from Cloudflare's CF-IPCountry header. Believed only
     * when the request really came through Cloudflare (same rule as ClientIp).
     */
    public static function country(array $server): string
    {
        $code = strtoupper(trim((string) ($server['HTTP_CF_IPCOUNTRY'] ?? '')));
        $viaCloudflare = ClientIp::isCloudflare((string) ($server['REMOTE_ADDR'] ?? ''));

        return $viaCloudflare && preg_match('/^[A-Z]{2}$/', $code) === 1 && $code !== 'XX' ? $code : '';
    }

    /** "en" from "en-CA,en;q=0.9,fr;q=0.8". */
    public static function language(string $header): string
    {
        return preg_match('/^\s*([a-z]{2,3})\b/i', $header, $m) === 1 ? strtolower($m[1]) : '';
    }

    /** Strips control characters and caps the length. */
    private static function clean(string $value, int $max): string
    {
        $value = preg_replace('/[\x00-\x1f\x7f]+/u', ' ', $value) ?? '';

        return trim(mb_substr($value, 0, $max));
    }
}
