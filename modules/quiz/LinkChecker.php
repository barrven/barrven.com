<?php

declare(strict_types=1);

namespace Modules\Quiz;

/**
 * Does a web page exist? Asked about the sources a model names for a lesson, because models
 * make up addresses (decisions.md D31). The address is the model's, steered by a visitor's topic, so
 * it must not reach anything of ours: https on port 443 only, the host's addresses must all be public,
 * the connection is pinned to the one that was checked, and every redirect is checked the same way.
 * Only the status is used; nothing from the page is read, kept or shown.
 */
final class LinkChecker
{
    private const MAX_REDIRECTS = 3;
    private const TIMEOUT = 4;

    /** An address we would link to: https, a real host name, no login, port or unsafe characters. */
    public static function isLinkable(string $url): bool
    {
        return strlen($url) <= 500
            && preg_match('~^https://(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9](?:[/?#][^\s<>"\'`\\\\\[\]{}|^\x00-\x20\x7f-\xff]*)?$~Di', $url) === 1;
    }

    public static function isPublicIp(string $ip): bool
    {
        // GLOBAL_RANGE also rules out shared addresses (100.64.0.0/10), which the server's own VPN uses.
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE) !== false;
    }

    public static function exists(string $url): bool
    {
        $deep = self::isDeep($url);
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            if (!self::isLinkable($url)) {
                return false;
            }
            $host = (string) parse_url($url, PHP_URL_HOST);
            $ips = gethostbynamel($host) ?: [];
            if ($ips === [] || array_filter($ips, static fn (string $ip): bool => !self::isPublicIp($ip)) !== []) {
                return false;
            }
            [$status, $next] = self::request($url, $host, $ips[0]);
            if ($status >= 200 && $status < 300) {
                // Many sites answer a missing page by sending you to their home page.
                return !$deep || self::isDeep($url);
            }
            if ($status < 300 || $status >= 400 || $next === '') {
                return false;
            }
            $url = $next;
        }

        return false;
    }

    private static function isDeep(string $url): bool
    {
        return trim((string) parse_url($url, PHP_URL_PATH), '/') !== '' || (string) parse_url($url, PHP_URL_QUERY) !== '';
    }

    /** @return array{int,string} the status (0 on failure) and where it redirects to */
    private static function request(string $url, string $host, string $ip): array
    {
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_RESOLVE => ["$host:443:$ip"],
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => self::TIMEOUT,
            CURLOPT_TIMEOUT => self::TIMEOUT,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; LinkCheck/1.0)',
            CURLOPT_WRITEFUNCTION => static fn ($curl, string $data): int => 0,   // stop at the first byte of the page
        ]);
        curl_exec($curl);

        return [(int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE), (string) curl_getinfo($curl, CURLINFO_REDIRECT_URL)];
    }
}
