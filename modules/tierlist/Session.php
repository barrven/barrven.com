<?php

declare(strict_types=1);

namespace Modules\Tierlist;

/**
 * The signed-in tier list user. A session is only honoured while the account
 * still exists, its password hasn't been reset since sign-in (session_version),
 * and it is inside the idle and absolute time limits.
 */
final class Session
{
    public const IDLE_SECONDS = 604800;     // 7 days without a request
    public const MAX_SECONDS = 2592000;     // 30 days after signing in, whatever the activity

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

    public static function start(int $userId, int $version, int $now): void
    {
        $_SESSION['tierlist_user'] = ['id' => $userId, 'v' => $version, 'login_at' => $now, 'seen' => $now];
    }

    /** @return array{id: int, username: string}|null */
    public static function user(): ?array
    {
        $session = $_SESSION['tierlist_user'] ?? null;
        $account = is_array($session) && is_int($session['id'] ?? null)
            ? (new Store())->findUserById($session['id'])
            : null;

        if (!self::valid($session, $account, time())) {
            unset($_SESSION['tierlist_user']);

            return null;
        }

        $_SESSION['tierlist_user']['seen'] = time();

        return ['id' => (int) $account['user_id'], 'username' => (string) $account['username']];
    }
}
