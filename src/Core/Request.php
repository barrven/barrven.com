<?php

declare(strict_types=1);

namespace Core;

/** Read-only helpers for the incoming request. */
final class Request
{
    /** Decoded URL path without query string, e.g. "/tierlist/lists/3". */
    public static function path(): string
    {
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
        $path = is_string($path) ? rawurldecode($path) : '/';

        return $path === '' ? '/' : $path;
    }

    /**
     * The site's own origin for links in emails and feeds. Production must have
     * APP_URL set: building links from the Host header would let a forged Host
     * put an attacker's domain in a password-reset email. Dev falls back to Host.
     */
    public static function baseUrl(): string
    {
        if (APP_URL !== '') {
            return APP_URL;
        }
        if (APP_ENV === 'production') {
            throw new \RuntimeException('APP_URL must be set in production.');
        }

        return (self::isHttps() ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost');
    }

    public static function isHttps(): bool
    {
        return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443;
    }

    /**
     * Whether cookies must carry Secure. Always in production on an https APP_URL: a request that
     * reaches the origin over plain HTTP (port 80, or a Cloudflare mode that talks HTTP to the
     * origin) must not be given a cookie the browser would later send in cleartext.
     */
    public static function secureCookies(): bool
    {
        return self::isHttps() || (APP_ENV === 'production' && str_starts_with(APP_URL, 'https://'));
    }

    /** True for fetch()/API requests that expect a JSON reply. */
    public static function wantsJson(): bool
    {
        $accept = $_SERVER['HTTP_ACCEPT'] ?? '';
        $contentType = $_SERVER['CONTENT_TYPE'] ?? '';

        return str_contains($accept, 'application/json')
            || str_contains($contentType, 'application/json')
            || isset($_SERVER['HTTP_X_CSRF_TOKEN']);
    }

    /** Decoded JSON body as an array; throws a 400 if it isn't valid JSON. */
    public static function json(): array
    {
        $data = json_decode((string) file_get_contents('php://input'), true);

        if (!is_array($data)) {
            throw new HttpException(400, 'Invalid JSON body');
        }

        return $data;
    }

    /** A query-string value as trimmed text; "" when missing or not a string. */
    public static function query(string $key): string
    {
        $value = $_GET[$key] ?? '';

        return is_string($value) ? trim($value) : '';
    }

    public static function post(string $key, string $default = ''): string
    {
        $value = $_POST[$key] ?? $default;

        return is_string($value) ? trim($value) : $default;
    }
}
