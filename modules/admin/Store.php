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

    /** New password and 2FA secret; clears any lockout and re-enables the account. */
    public function resetCredentials(int $id, string $passwordHash, string $totpSecret): void
    {
        $stmt = $this->db->prepare(
            'UPDATE admins SET password_hash = :p, totp_secret = :t, totp_last_step = 0,
                    failed_logins = 0, locked_until = 0, disabled = 0 WHERE admin_id = :id'
        );
        $stmt->execute([':p' => $passwordHash, ':t' => $totpSecret, ':id' => $id]);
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
}
