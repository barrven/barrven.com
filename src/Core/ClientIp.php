<?php

declare(strict_types=1);

namespace Core;

/**
 * The visitor's IP address (quiz rate limiting, visitor stats).
 *
 * The site sits behind Cloudflare, so REMOTE_ADDR is a Cloudflare edge address
 * shared by many visitors. Cloudflare passes the real address in
 * CF-Connecting-IP, but anyone can send that header themselves, so it is only
 * believed when the connection really comes from a Cloudflare address.
 * Anything else (direct hits, local dev, an outdated range list) falls back to
 * REMOTE_ADDR, which can only make the limit stricter, never bypassable.
 *
 * Ranges: https://www.cloudflare.com/ips/ (they change rarely; update here).
 */
final class ClientIp
{
    public const CLOUDFLARE_RANGES = [
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22',
        '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20',
        '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
        '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32',
        '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
    ];

    /** @param array<string,mixed> $server usually $_SERVER */
    public static function resolve(array $server): string
    {
        $remote = is_string($server['REMOTE_ADDR'] ?? null) ? $server['REMOTE_ADDR'] : '';
        $forwarded = is_string($server['HTTP_CF_CONNECTING_IP'] ?? null) ? trim($server['HTTP_CF_CONNECTING_IP']) : '';

        if ($forwarded !== '' && filter_var($forwarded, FILTER_VALIDATE_IP) !== false && self::isCloudflare($remote)) {
            return $forwarded;
        }

        return $remote !== '' ? $remote : 'unknown';
    }

    public static function isCloudflare(string $ip): bool
    {
        foreach (self::CLOUDFLARE_RANGES as $range) {
            if (self::inRange($ip, $range)) {
                return true;
            }
        }

        return false;
    }

    private static function inRange(string $ip, string $cidr): bool
    {
        [$base, $bits] = explode('/', $cidr);
        $a = @inet_pton($ip);
        $b = inet_pton($base);
        if ($a === false || $b === false || strlen($a) !== strlen($b)) {
            return false;   // invalid address, or IPv4 vs IPv6 mismatch
        }

        $bits = (int) $bits;
        $fullBytes = intdiv($bits, 8);
        if (substr($a, 0, $fullBytes) !== substr($b, 0, $fullBytes)) {
            return false;
        }
        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rest)) & 0xFF;

        return (ord($a[$fullBytes]) & $mask) === (ord($b[$fullBytes]) & $mask);
    }
}
