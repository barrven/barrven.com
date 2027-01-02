<?php

declare(strict_types=1);

namespace Modules\Account;

use Core\Security;

/**
 * Who is signed in to a site account. This is the account module's API for
 * the other modules (tier list, quiz): they call Auth::user() and link to
 * Auth::loginUrl() / registerUrl(), and never read the session key themselves.
 * Admins are separate (modules/admin) and never use this.
 *
 * A session is only honoured while the account still exists, its password
 * hasn't been reset since sign-in (session_version), and it is inside the idle
 * and absolute time limits.
 */
final class Auth
{
    public const SESSION_KEY = 'account_user';

    public const IDLE_SECONDS = Security::KEEP_SECONDS;    // 30 days without a request
    public const MAX_SECONDS = Security::KEEP_SECONDS;     // 30 days after signing in, whatever the activity

    /** Pure check of the stored session data against the account row, so it can be unit tested. */
    public static function valid(mixed $session, ?array $account, int $now): bool
    {
        return is_array($session)
            && $account !== null
            && isset($session['id'], $session['v'], $session['login_at'], $session['seen'])
            && is_int($session['id']) && is_int($session['v'])
            && is_int($session['login_at']) && is_int($session['seen'])
            && $session['id'] === (int) $account['user_id']
            && $session['v'] === (int) $account['session_version']
            && $now - $session['seen'] <= self::IDLE_SECONDS
            && $now - $session['login_at'] <= self::MAX_SECONDS;
    }

    /**
     * @param Store|null $store tests pass one over an in-memory database
     * @return array{id: int, username: string}|null
     */
    public static function user(?Store $store = null): ?array
    {
        $session = $_SESSION[self::SESSION_KEY] ?? null;
        $account = is_array($session) && is_int($session['id'] ?? null)
            ? ($store ?? new Store())->findUserById($session['id'])
            : null;

        if (!self::valid($session, $account, time())) {
            unset($_SESSION[self::SESSION_KEY]);

            return null;
        }

        $_SESSION[self::SESSION_KEY]['seen'] = time();

        return ['id' => (int) $account['user_id'], 'username' => (string) $account['username']];
    }

    /** New session id first, so a planted session id can't be reused (session fixation). */
    public static function signIn(int $userId, int $version, int $now): void
    {
        Security::regenerateSession();
        $_SESSION[self::SESSION_KEY] = ['id' => $userId, 'v' => $version, 'login_at' => $now, 'seen' => $now];
        Security::keepSession(self::SESSION_KEY, $now);
    }

    public static function signOut(): void
    {
        unset($_SESSION[self::SESSION_KEY]);
        Security::releaseSession(self::SESSION_KEY);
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
