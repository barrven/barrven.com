<?php

declare(strict_types=1);

namespace Modules\Admin;

use Core\ClientIp;
use Core\Request;
use Core\Security;

/**
 * "Remember this device": a random token in an HttpOnly cookie (only its SHA-256
 * is stored) that signs the admin back in for 90 days after the normal session
 * (30 minutes idle, 8 hours) has ended. The 90 days are fixed from the moment the
 * device was remembered. Signing out, forgetting the device, or resetting the
 * admin's credentials ends it.
 */
final class Devices
{
    public const COOKIE = 'barrven_admin_device';
    public const DAYS = 90;
    public const TTL = self::DAYS * 86400;

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /** Remembers the browser making this request; returns the new device id. */
    public static function remember(Store $store, int $adminId): int
    {
        $token = bin2hex(random_bytes(32));
        $id = $store->createDevice(
            $adminId,
            self::hash($token),
            self::label((string) ($_SERVER['HTTP_USER_AGENT'] ?? '')),
            Audit::clean(ClientIp::resolve($_SERVER)),
            time(),
            self::TTL
        );
        self::setCookie($token, time() + self::TTL);

        return $id;
    }

    /**
     * Starts an admin session from the cookie, if it names a live device of an
     * enabled admin. Returns the admin row, or null (and drops a dead cookie).
     */
    public static function restore(Store $store): ?array
    {
        $token = $_COOKIE[self::COOKIE] ?? null;
        if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/', $token)) {
            return null;
        }

        $now = time();
        $device = $store->findDevice(self::hash($token), $now);
        $admin = $device !== null ? $store->findById((int) $device['admin_id']) : null;
        if ($device === null || $admin === null || (int) $admin['disabled'] === 1) {
            self::clearCookie();
            return null;
        }

        $store->touchDevice((int) $device['device_id'], $now);
        Security::regenerateSession();
        $_SESSION['admin'] = ['id' => (int) $admin['admin_id'], 'login_at' => $now, 'seen' => $now, 'device' => (int) $device['device_id']];

        return $admin;
    }

    /** Id of the remembered device behind the current request's cookie, if any. */
    public static function currentId(Store $store): ?int
    {
        $token = $_COOKIE[self::COOKIE] ?? null;
        if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/', $token)) {
            return null;
        }
        $device = $store->findDevice(self::hash($token), time());

        return $device !== null ? (int) $device['device_id'] : null;
    }

    /** Forgets this browser's device (on sign-out). */
    public static function forgetCurrent(Store $store): void
    {
        $token = $_COOKIE[self::COOKIE] ?? null;
        if (is_string($token) && $token !== '') {
            $store->deleteDeviceByHash(self::hash($token));
        }
        self::clearCookie();
    }

    public static function clearCookie(): void
    {
        self::setCookie('', time() - 86400);
        unset($_COOKIE[self::COOKIE]);
    }

    /** "Firefox on Linux" from a user agent; the raw string is never stored. */
    public static function label(string $userAgent): string
    {
        $browser = 'Browser';
        foreach (['Edg' => 'Edge', 'OPR' => 'Opera', 'Firefox' => 'Firefox', 'Chrome' => 'Chrome', 'Safari' => 'Safari'] as $needle => $name) {
            if (str_contains($userAgent, $needle)) {
                $browser = $name;
                break;
            }
        }

        $os = 'unknown system';
        foreach (['iPhone' => 'iPhone', 'iPad' => 'iPad', 'Android' => 'Android', 'Windows' => 'Windows', 'Mac OS X' => 'macOS', 'CrOS' => 'ChromeOS', 'Linux' => 'Linux'] as $needle => $name) {
            if (str_contains($userAgent, $needle)) {
                $os = $name;
                break;
            }
        }

        return "$browser on $os";
    }

    private static function setCookie(string $value, int $expires): void
    {
        if (headers_sent()) {
            return; // command-line tests
        }
        setcookie(self::COOKIE, $value, [
            'expires' => $expires,
            'path' => '/admin',
            'secure' => Request::isHttps(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
}
