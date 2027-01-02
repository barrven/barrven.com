<?php

declare(strict_types=1);

namespace Core;

/** Session hardening, security headers and CSRF protection for every request. */
final class Security
{
    public const SESSION_NAME = 'barrven_sid'; // named in the privacy policy

    /** How long a sign-in (site account or admin) lasts: 30 days. */
    public const KEEP_SECONDS = 2592000;

    /** How long an unused session with nobody signed in is stored. */
    private const ANONYMOUS_SECONDS = 86400;

    private const PURGE_EVERY = 3600;

    public static function startSession(): void
    {
        if (session_status() !== PHP_SESSION_NONE) {
            return;
        }

        ini_set('session.use_strict_mode', '1');    // reject session IDs the server didn't issue
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');

        // Our own folder: the system's shared one is emptied of any session idle for 24 minutes
        // (session.gc_maxlifetime, by a cron job that ignores ini_set), which signed people out.
        $dir = STORAGE_ROOT . '/sessions';
        if ((is_dir($dir) || @mkdir($dir, 0700, true) || is_dir($dir)) && is_writable($dir)) {
            session_save_path($dir);
            ini_set('session.gc_probability', '0');  // purgeSessions() does it
            self::purgeSessions($dir, time());
        } else {
            error_log("Session folder $dir is not writable: sign-ins will end early");
        }

        session_name(self::SESSION_NAME);
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'domain' => '',
            'secure' => Request::secureCookies(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
    }

    /** New session ID after a login, so a planted ID can't be reused (session fixation). */
    public static function regenerateSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {   // there is none in the CLI tests
            session_regenerate_id(true);
            self::sendKeptCookie();
        }
    }

    /**
     * Keeps this browser's session for KEEP_SECONDS, even after the browser is closed. Call
     * right after a sign-in; $key names it, so that signing out of a site account doesn't
     * shorten an admin sign-in in the same browser, or the reverse.
     */
    public static function keepSession(string $key, int $now): void
    {
        $_SESSION['_keep'][$key] = $now + self::KEEP_SECONDS;
        self::sendKeptCookie();
    }

    /** Ends keepSession() for $key. Call before regenerateSession() when signing out. */
    public static function releaseSession(string $key): void
    {
        unset($_SESSION['_keep'][$key]);
        if (($_SESSION['_keep'] ?? []) === []) {
            unset($_SESSION['_keep']);
        }
    }

    /** Re-sends the session cookie with an expiry date. PHP's own one ends with the browser. */
    private static function sendKeptCookie(): void
    {
        $until = max([0, ...array_values($_SESSION['_keep'] ?? [])]);
        if ($until <= time() || session_status() !== PHP_SESSION_ACTIVE || headers_sent()) {
            return;
        }
        setcookie(self::SESSION_NAME, (string) session_id(), [
            'expires' => $until,
            'path' => '/',
            'secure' => Request::secureCookies(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    /**
     * Deletes old session files, at most once an hour: signed-in ones after KEEP_SECONDS
     * without a request, the rest (mostly bots) after a day.
     */
    public static function purgeSessions(string $dir, int $now): void
    {
        $marker = $dir . '/.purged';
        if (is_file($marker) && $now - (int) filemtime($marker) < self::PURGE_EVERY) {
            return;
        }
        @touch($marker, $now);

        foreach (glob($dir . '/sess_*') ?: [] as $file) {
            $idle = $now - (int) @filemtime($file);   // another request may have deleted it
            if ($idle > self::KEEP_SECONDS
                || ($idle > self::ANONYMOUS_SECONDS && !str_contains((string) @file_get_contents($file), '_keep|'))) {
                @unlink($file);
            }
        }
    }

    public static function sendHeaders(): void
    {
        if (headers_sent()) {
            return;
        }

        // Scripts only from this site: no inline <script>, no inline event
        // handlers, no third-party CDNs (the one exception is Cloudflare
        // Turnstile, used by the contact form and the account sign-in forms,
        // loaded only through site.turnstile in core/site.js). Inline styles stay allowed because
        // the sheet-music renderer and several views set element styles.
        $csp = implode('; ', [
            "default-src 'self'",
            "script-src 'self' https://challenges.cloudflare.com",
            "style-src 'self' 'unsafe-inline'",
            "img-src 'self' data: blob:",
            "media-src 'self' blob:",
            "font-src 'self'",
            "frame-src https://www.youtube-nocookie.com https://challenges.cloudflare.com",
            "connect-src 'self'",
            "object-src 'none'",
            "base-uri 'self'",
            "form-action 'self'",
            "frame-ancestors 'none'",
        ]);

        header('Content-Security-Policy: ' . $csp);
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=()');
        header('Cross-Origin-Opener-Policy: same-origin');

        if (Request::isHttps()) {
            header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
        }
    }

    public static function csrfToken(): string
    {
        if (empty($_SESSION['_csrf']) || !is_string($_SESSION['_csrf'])) {
            $_SESSION['_csrf'] = bin2hex(random_bytes(32));
        }

        return $_SESSION['_csrf'];
    }

    /**
     * Paths called by other software (no session, no same-site Origin), so the
     * CSRF check can't apply. Each must protect itself: size caps, rate limits.
     */
    public const CSRF_EXEMPT = ['/api/feedback', '/donate/webhook', '/billing/webhook'];

    public static function isUnsafeMethod(string $method): bool
    {
        return !in_array($method, ['GET', 'HEAD', 'OPTIONS'], true);
    }

    /**
     * Every POST/PUT/PATCH/DELETE must carry the session's CSRF token, either
     * as a "_csrf" form field or an "X-CSRF-Token" header (site.js adds the
     * header to fetch calls), and must not come from another origin.
     */
    public static function verifyCsrf(): void
    {
        $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
        if ($origin !== '') {
            $originHost = (string) parse_url($origin, PHP_URL_HOST);
            $originPort = parse_url($origin, PHP_URL_PORT);
            if ($originPort !== null) {
                $originHost .= ':' . $originPort;
            }
        }
        if ($origin !== '' && $originHost !== ($_SERVER['HTTP_HOST'] ?? '')) {
            throw new HttpException(403, 'Cross-origin request refused');
        }

        $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['_csrf'] ?? '');
        $expected = $_SESSION['_csrf'] ?? '';

        if (!is_string($sent) || !is_string($expected) || $expected === '' || !hash_equals($expected, $sent)) {
            // 403, not 419: Apache doesn't know 419 and sent it on as a 500.
            throw new HttpException(403, 'Your session expired. Reload the page and try again.');
        }
    }
}
