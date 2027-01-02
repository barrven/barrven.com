<?php

declare(strict_types=1);

namespace Modules\Admin;

use Core\HttpException;
use Core\Request;
use Core\Response;
use Core\Security;

/**
 * Gatekeeper for every admin page. Each admin controller action starts with
 * Guard::require(), which fails closed: no valid session means a redirect
 * to the sign-in page (or a 401 for fetch calls) and the request stops.
 */
final class Guard
{
    public const IDLE_SECONDS = Security::KEEP_SECONDS;    // signed out after 30 days of inactivity
    public const MAX_SECONDS = Security::KEEP_SECONDS;     // ... and always 30 days after signing in
    public const PENDING_SECONDS = 300;     // time allowed between password and 2FA code

    /** Higher number = more access. Unknown roles get none. */
    private const ROLES = ['editor' => 1, 'owner' => 2];

    public static function roleAtLeast(string $have, string $need): bool
    {
        return isset(self::ROLES[$have], self::ROLES[$need]) && self::ROLES[$have] >= self::ROLES[$need];
    }

    /** Pure check of the stored session data, so it can be unit tested. */
    public static function sessionValid(mixed $session, int $now): bool
    {
        return is_array($session)
            && isset($session['id'], $session['v'], $session['login_at'], $session['seen'])
            && is_int($session['id']) && is_int($session['v'])
            && is_int($session['login_at']) && is_int($session['seen'])
            && $now - $session['seen'] <= self::IDLE_SECONDS
            && $now - $session['login_at'] <= self::MAX_SECONDS;
    }

    /**
     * Whether a valid session still belongs to the admin's current credentials: its generation
     * matches (a reset or "sign out everywhere" bumps it), and the remembered device it is tied
     * to, if any, hasn't been forgotten. Pure, so it can be unit tested.
     */
    public static function sessionCurrent(array $session, array $admin, bool $deviceAlive): bool
    {
        return (int) $admin['disabled'] !== 1
            && $session['v'] === (int) $admin['session_version']
            && (!isset($session['device']) || $deviceAlive);
    }

    /** What a new session stores for $admin. */
    public static function newSession(array $admin, int $now, ?int $deviceId = null): array
    {
        $session = ['id' => (int) $admin['admin_id'], 'v' => (int) $admin['session_version'], 'login_at' => $now, 'seen' => $now];
        if ($deviceId !== null) {
            $session['device'] = $deviceId;
        }

        return $session;
    }

    /** The signed-in admin's current database row, or null. Also refreshes the idle timer. */
    public static function current(): ?array
    {
        $session = $_SESSION['admin'] ?? null;
        if (!self::sessionValid($session, time())) {
            unset($_SESSION['admin']);

            // A remembered device (90 days) starts a fresh session in place of the expired one.
            return Devices::restore(new Store());
        }

        // Re-read the account every request, so disabling or deleting an admin, resetting their
        // credentials, signing out everywhere or forgetting this session's device takes effect at once.
        $store = new Store();
        $admin = $store->findById($session['id']);
        $deviceAlive = isset($session['device']) && is_int($session['device'])
            && $store->deviceAlive($session['id'], $session['device'], time());
        if ($admin === null || !self::sessionCurrent($session, $admin, $deviceAlive)) {
            unset($_SESSION['admin']);
            return null;
        }

        $_SESSION['admin']['seen'] = time();

        return $admin;
    }

    /** Admin who has passed the password step but not yet entered a 2FA code. */
    public static function pending(): ?array
    {
        $pending = $_SESSION['admin_pending'] ?? null;
        if (!is_array($pending) || !isset($pending['id'], $pending['at']) || !is_int($pending['id']) || !is_int($pending['at'])
            || time() - $pending['at'] > self::PENDING_SECONDS) {
            unset($_SESSION['admin_pending']);
            return null;
        }

        $admin = (new Store())->findById($pending['id']);
        if ($admin === null || (int) $admin['disabled'] === 1) {
            unset($_SESSION['admin_pending']);
            return null;
        }

        return $admin;
    }

    /**
     * Returns the signed-in admin, or ends the request. Call first in every admin action.
     *
     * @throws HttpException 403 when the admin's role is below $role
     */
    public static function require(string $role = 'editor'): array
    {
        $admin = self::current();

        if ($admin === null) {
            $response = Request::wantsJson()
                ? Response::json(['error' => 'Not signed in'], 401)
                : Response::redirect('/admin/login');
            $response->withHeader('Cache-Control', 'no-store')->send();
            exit;
        }

        if (!self::roleAtLeast((string) $admin['role'], $role)) {
            throw new HttpException(403);
        }

        return $admin;
    }
}
