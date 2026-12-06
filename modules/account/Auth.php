<?php

declare(strict_types=1);

namespace Modules\Account;

use Core\Security;

/**
 * Who is signed in to a site account. This is the account module's API for
 * the other modules (tier list, quiz): they call Auth::user() and link to
 * Auth::loginUrl() / registerUrl(), and never read the session key themselves.
 * Admins are separate (modules/admin) and never use this.
 */
final class Auth
{
    public const SESSION_KEY = 'account_user';

    /** @return array{id: int, username: string}|null */
    public static function user(): ?array
    {
        $user = $_SESSION[self::SESSION_KEY] ?? null;
        if (!is_array($user) || !is_int($user['id'] ?? null) || !is_string($user['username'] ?? null)) {
            return null;
        }

        return ['id' => $user['id'], 'username' => $user['username']];
    }

    /** New session id first, so a planted session id can't be reused (session fixation). */
    public static function signIn(int $userId, string $username): void
    {
        Security::regenerateSession();
        $_SESSION[self::SESSION_KEY] = ['id' => $userId, 'username' => $username];
    }

    public static function signOut(): void
    {
        unset($_SESSION[self::SESSION_KEY]);
        Security::regenerateSession();
    }

    /** Log-in page that comes back to $next afterwards. */
    public static function loginUrl(string $next = '/'): string
    {
        return '/account/login' . self::nextQuery($next);
    }

    /** Sign-up page that comes back to $next afterwards. */
    public static function registerUrl(string $next = '/'): string
    {
        return '/account/register' . self::nextQuery($next);
    }

    /**
     * $next if it is a path on this site, otherwise $default. Refuses anything
     * a browser could read as another site ("//evil.com", "/\evil.com",
     * "https://..."), so the ?next= parameter can't be an open redirect.
     */
    public static function safeNext(mixed $next, string $default = '/'): string
    {
        if (!is_string($next) || strlen($next) > 300 || !preg_match('#^/(?![/\\\\])[A-Za-z0-9/_.~%?=&+-]*$#', $next)) {
            return $default;
        }

        return $next;
    }

    private static function nextQuery(string $next): string
    {
        $next = self::safeNext($next);

        return $next === '/' ? '' : '?next=' . rawurlencode($next);
    }
}
