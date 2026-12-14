<?php

declare(strict_types=1);

namespace Core;

/**
 * The visitor's answer to the cookie banner (templates/consent-banner.php,
 * public/assets/core/consent.js, POST /consent in modules/analytics).
 *
 *   Consent::choice()      'granted', 'denied', or null if not answered yet
 *   Consent::granted()     true only after "Accept"
 *   Consent::visitorId()   the visitor id cookie, null without consent
 *
 * Both cookies are set by the server, not by script, because Safari limits
 * script-set cookies to 7 days. barrven_consent stays readable by scripts so
 * future ad code can check it; barrven_vid is HttpOnly. Both last 13 months
 * from the moment of the choice and are not extended on later visits, after
 * which the banner asks again.
 */
final class Consent
{
    public const COOKIE = 'barrven_consent';
    public const VISITOR_COOKIE = 'barrven_vid';
    public const DAYS = 395; // 13 months

    public static function choice(): ?string
    {
        $value = $_COOKIE[self::COOKIE] ?? null;

        return $value === 'granted' || $value === 'denied' ? $value : null;
    }

    public static function granted(): bool
    {
        return self::choice() === 'granted';
    }

    /** Records the choice. "Accept" also issues a visitor id; "Reject" removes it. */
    public static function save(bool $granted): void
    {
        $value = $granted ? 'granted' : 'denied';
        self::setCookie(self::COOKIE, $value, false);
        $_COOKIE[self::COOKIE] = $value;

        if ($granted) {
            self::visitorId(true);
        } else {
            self::forgetVisitor();
        }
    }

    /**
     * The visitor id (32 hex characters), or null without consent. With
     * $create, a missing or malformed id is replaced by a new one.
     */
    public static function visitorId(bool $create = false): ?string
    {
        if (!self::granted()) {
            return null;
        }
        $id = $_COOKIE[self::VISITOR_COOKIE] ?? null;
        if (is_string($id) && preg_match('/^[a-f0-9]{32}$/', $id) === 1) {
            return $id;
        }
        if (!$create) {
            return null;
        }

        $id = bin2hex(random_bytes(16));
        self::setCookie(self::VISITOR_COOKIE, $id, true);
        $_COOKIE[self::VISITOR_COOKIE] = $id;

        return $id;
    }

    /** Deletes the visitor id cookie, if the browser has one. */
    public static function forgetVisitor(): void
    {
        if (!isset($_COOKIE[self::VISITOR_COOKIE])) {
            return;
        }
        self::setCookie(self::VISITOR_COOKIE, '', true, 1);
        unset($_COOKIE[self::VISITOR_COOKIE]);
    }

    private static function setCookie(string $name, string $value, bool $httpOnly, ?int $expires = null): void
    {
        if (headers_sent()) {
            return; // command-line tests
        }
        setcookie($name, $value, [
            'expires' => $expires ?? time() + self::DAYS * 86400,
            'path' => '/',
            'secure' => Request::secureCookies(),
            'httponly' => $httpOnly,
            'samesite' => 'Lax',
        ]);
    }
}
