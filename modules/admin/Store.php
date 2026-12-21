<?php

declare(strict_types=1);

namespace Modules\Admin;

use Core\Db;
use PDO;

/** Database access for admin accounts and the admin audit trail. */
final class Store
{
    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Db::module('admin');
    }

    public function findByUsername(string $username): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM admins WHERE username = :u');
        $stmt->execute([':u' => $username]);

        return $stmt->fetch() ?: null;
    }

    public function findById(int $id): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM admins WHERE admin_id = :id');
        $stmt->execute([':id' => $id]);

        return $stmt->fetch() ?: null;
    }

    public function create(string $username, string $email, string $passwordHash, string $totpSecret, string $role): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO admins (username, email, password_hash, role, totp_secret, created_at)
             VALUES (:u, :e, :p, :r, :t, :now)'
        );
        $stmt->execute([':u' => $username, ':e' => $email, ':p' => $passwordHash, ':r' => $role, ':t' => $totpSecret, ':now' => time()]);

        return (int) $this->db->lastInsertId();
    }

    /**
     * New password and 2FA secret; clears any lockout and re-enables the account. A reset means
     * the old credentials may be compromised, so every signed-in browser and remembered device
     * of this admin is signed out too.
     */
    public function resetCredentials(int $id, string $passwordHash, string $totpSecret): void
    {
        $stmt = $this->db->prepare(
            'UPDATE admins SET password_hash = :p, totp_secret = :t, totp_last_step = 0,
                    failed_logins = 0, locked_until = 0, disabled = 0 WHERE admin_id = :id'
        );
        $stmt->execute([':p' => $passwordHash, ':t' => $totpSecret, ':id' => $id]);

        $this->signOutEverywhere($id);
    }

    /**
     * Ends every session of this admin (Guard::current() compares session_version) and
     * forgets every remembered device. Returns the new session_version.
     */
    public function signOutEverywhere(int $id): int
    {
        $stmt = $this->db->prepare('UPDATE admins SET session_version = session_version + 1 WHERE admin_id = :id');
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();
        $this->deleteDevices($id);

        return (int) ($this->findById($id)['session_version'] ?? 0);
    }

    /** Sets an admin's role ('owner' or 'editor'; the CLI checks it with Guard::roleAtLeast()). */
    public function setRole(int $id, string $role): void
    {
        $stmt = $this->db->prepare('UPDATE admins SET role = :r WHERE admin_id = :id');
        $stmt->bindValue(':r', $role);
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();
    }

    public function updatePasswordHash(int $id, string $hash): void
    {
        $this->db->prepare('UPDATE admins SET password_hash = :p WHERE admin_id = :id')->execute([':p' => $hash, ':id' => $id]);
    }

    /** Count a failed password or 2FA attempt; after $max in a row, lock the account for $lockSeconds. */
    public function recordFailure(int $id, int $max, int $lockSeconds): void
    {
        $stmt = $this->db->prepare(
            'UPDATE admins SET
                 locked_until  = CASE WHEN failed_logins + 1 >= :max THEN :until ELSE locked_until END,
                 failed_logins = CASE WHEN failed_logins + 1 >= :max THEN 0 ELSE failed_logins + 1 END
             WHERE admin_id = :id'
        );
        // Bind as integers: PDO would send strings, and SQLite sorts every integer below every
        // text value, so "failed_logins + 1 >= '5'" would never be true and nothing would lock.
        $stmt->bindValue(':max', $max, PDO::PARAM_INT);
        $stmt->bindValue(':until', time() + $lockSeconds, PDO::PARAM_INT);
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();
    }

    public function recordLogin(int $id, int $totpStep): void
    {
        $stmt = $this->db->prepare(
            'UPDATE admins SET failed_logins = 0, locked_until = 0, totp_last_step = :step, last_login_at = :now
             WHERE admin_id = :id'
        );
        $stmt->execute([':step' => $totpStep, ':now' => time(), ':id' => $id]);
    }

    public function audit(string $action, ?int $adminId, string $username, string $target, string $ip): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO admin_audit (admin_id, username, action, target, ip, created_at)
             VALUES (:a, :u, :act, :t, :ip, :now)'
        );
        $stmt->execute([':a' => $adminId, ':u' => $username, ':act' => $action, ':t' => $target, ':ip' => $ip, ':now' => time()]);
    }

    /** @return list<array<string, mixed>> */
    public function recentAudit(int $limit = 10): array
    {
        $stmt = $this->db->prepare('SELECT * FROM admin_audit ORDER BY audit_id DESC LIMIT :n');
        $stmt->bindValue(':n', $limit, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll();
    }

    // ---- Remembered devices ----

    public function createDevice(int $adminId, string $tokenHash, string $label, string $ip, int $now, int $ttlSeconds): int
    {
        $this->db->prepare('DELETE FROM admin_devices WHERE expires_at <= :now')->execute([':now' => $now]);

        $stmt = $this->db->prepare(
            'INSERT INTO admin_devices (admin_id, token_hash, label, ip, created_at, last_used_at, expires_at)
             VALUES (:a, :h, :l, :ip, :now, :now, :exp)'
        );
        $stmt->bindValue(':a', $adminId, PDO::PARAM_INT);
        $stmt->bindValue(':h', $tokenHash);
        $stmt->bindValue(':l', $label);
        $stmt->bindValue(':ip', $ip);
        $stmt->bindValue(':now', $now, PDO::PARAM_INT);
        $stmt->bindValue(':exp', $now + $ttlSeconds, PDO::PARAM_INT);
        $stmt->execute();

        return (int) $this->db->lastInsertId();
    }

    /** The device for a cookie token's hash, only while it hasn't expired. */
    public function findDevice(string $tokenHash, int $now): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM admin_devices WHERE token_hash = :h AND expires_at > :now');
        $stmt->bindValue(':h', $tokenHash);
        $stmt->bindValue(':now', $now, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetch() ?: null;
    }

    /** True while the device row exists and hasn't expired: a session started from it ends when it goes. */
    public function deviceAlive(int $adminId, int $deviceId, int $now): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM admin_devices WHERE device_id = :id AND admin_id = :a AND expires_at > :now');
        $stmt->bindValue(':id', $deviceId, PDO::PARAM_INT);
        $stmt->bindValue(':a', $adminId, PDO::PARAM_INT);
        $stmt->bindValue(':now', $now, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchColumn() !== false;
    }

    public function touchDevice(int $deviceId, int $now): void
    {
        $stmt = $this->db->prepare('UPDATE admin_devices SET last_used_at = :now WHERE device_id = :id');
        $stmt->bindValue(':now', $now, PDO::PARAM_INT);
        $stmt->bindValue(':id', $deviceId, PDO::PARAM_INT);
        $stmt->execute();
    }

    /** @return list<array<string, mixed>> the admin's live remembered devices, most recently used first */
    public function devicesFor(int $adminId, int $now): array
    {
        $stmt = $this->db->prepare(
            'SELECT device_id, label, ip, created_at, last_used_at, expires_at FROM admin_devices
             WHERE admin_id = :a AND expires_at > :now ORDER BY last_used_at DESC'
        );
        $stmt->bindValue(':a', $adminId, PDO::PARAM_INT);
        $stmt->bindValue(':now', $now, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll();
    }

    /** Forgets one device; scoped to the admin so nobody can forget another admin's. True if a row went. */
    public function deleteDevice(int $adminId, int $deviceId): bool
    {
        $stmt = $this->db->prepare('DELETE FROM admin_devices WHERE device_id = :id AND admin_id = :a');
        $stmt->bindValue(':id', $deviceId, PDO::PARAM_INT);
        $stmt->bindValue(':a', $adminId, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->rowCount() > 0;
    }

    public function deleteDevices(int $adminId): void
    {
        $stmt = $this->db->prepare('DELETE FROM admin_devices WHERE admin_id = :a');
        $stmt->bindValue(':a', $adminId, PDO::PARAM_INT);
        $stmt->execute();
    }

    public function deleteDeviceByHash(string $tokenHash): void
    {
        $this->db->prepare('DELETE FROM admin_devices WHERE token_hash = :h')->execute([':h' => $tokenHash]);
    }
}
