<?php

declare(strict_types=1);

namespace Modules\Admin;

use Core\HttpException;
use Core\Request;
use Core\Response;

/**
 * Gatekeeper for every admin page. Each admin controller action starts with
 * Guard::require(), which fails closed: no valid session means a redirect
 * to the sign-in page (or a 401 for fetch calls) and the request stops.
 */
final class Guard
{
    public const IDLE_SECONDS = 1800;       // signed out after 30 minutes of inactivity
    public const MAX_SECONDS = 28800;       // ... and always after 8 hours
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
            && isset($session['id'], $session['login_at'], $session['seen'])
            && is_int($session['id'])
            && is_int($session['login_at']) && is_int($session['seen'])
            && $now - $session['seen'] <= self::IDLE_SECONDS
            && $now - $session['login_at'] <= self::MAX_SECONDS;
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

        // Re-read the account every request, so disabling or deleting an admin takes effect at once.
        $admin = (new Store())->findById($session['id']);
        if ($admin === null || (int) $admin['disabled'] === 1) {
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
