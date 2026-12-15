<?php

declare(strict_types=1);

namespace Modules\Account;

use Core\Db;
use PDO;

/** Data access for site accounts, pending sign-ups and password resets (account.sqlite). */
final class Store
{
    /** Name of the one-time copy of the accounts that used to live in tierlist.sqlite. */
    public const LEGACY_IMPORT = 'tierlist-users';

    private const USER_COLUMNS = 'user_id, username, email, password_hash, email_verified_at, failed_logins, locked_until, session_version, created_at';

    private PDO $db;

    /** Tests pass an in-memory database (with the migration run); the site uses storage/db/account.sqlite. */
    public function __construct(?PDO $db = null)
    {
        if ($db !== null) {
            $this->db = $db;
            $this->fillEmailKeys();
            $this->fillUsernameKeys();
            return;
        }

        $this->db = Db::module('account');
        if (!$this->imported(self::LEGACY_IMPORT)) {
            $legacy = STORAGE_ROOT . '/db/tierlist.sqlite';
            $this->importLegacyUsers(is_file($legacy) ? Db::module('tierlist') : null);
        }
        $this->fillEmailKeys();
        $this->fillUsernameKeys();
    }

    /**
     * The address reduced to what decides the inbox, for "is this email taken?":
     * lower case, any "+tag" dropped from the part before the @, and for Gmail
     * the dots dropped too (googlemail.com is the same as gmail.com).
     */
    public static function emailKey(string $email): string
    {
        $email = strtolower(trim($email));
        $at = strrpos($email, '@');
        if ($at === false) {
            return $email;
        }

        $local = substr($email, 0, $at);
        $domain = substr($email, $at + 1);
        $plus = strpos($local, '+');
        if ($plus !== false && $plus > 0) {
            $local = substr($local, 0, $plus);
        }
        if ($domain === 'googlemail.com') {
            $domain = 'gmail.com';
        }
        if ($domain === 'gmail.com') {
            $local = str_replace('.', '', $local);
        }

        return $local . '@' . $domain;
    }

    /**
     * Gives every account without one an email_key (accounts from before the
     * column, and imported ones). If an older account already holds the same
     * key the later one is left without, so it keeps working but blocks nothing.
     */
    private function fillEmailKeys(): void
    {
        $rows = $this->db->query('SELECT user_id, email FROM users WHERE email IS NOT NULL AND email_key IS NULL ORDER BY user_id')
            ->fetchAll(PDO::FETCH_ASSOC);
        $update = $this->db->prepare('UPDATE users SET email_key = :key WHERE user_id = :id');
        foreach ($rows as $row) {
            $update->bindValue(':key', self::emailKey((string) $row['email']));
            $update->bindValue(':id', (int) $row['user_id'], PDO::PARAM_INT);
            try {
                $update->execute();
            } catch (\PDOException) {
                // Another account has this key already: see above.
            }
        }
    }

    /**
     * Gives every account without one a username_key (accounts from before the column, and
     * imported ones). As with email keys, a later account whose name differs from an older
     * one only in case is left without, so it keeps working but blocks nothing.
     */
    private function fillUsernameKeys(): void
    {
        $ids = $this->db->query('SELECT user_id FROM users WHERE username_key IS NULL ORDER BY user_id')->fetchAll(PDO::FETCH_COLUMN);
        $update = $this->db->prepare('UPDATE users SET username_key = lower(username) WHERE user_id = :id');
        foreach ($ids as $id) {
            $update->bindValue(':id', (int) $id, PDO::PARAM_INT);
            try {
                $update->execute();
            } catch (\PDOException) {
                // An older account has this name in another case: see above.
            }
        }
    }

    /** True when an account already uses this address or an alias of it. */
    public function emailTaken(string $email): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM users WHERE email = ? OR email_key = ? LIMIT 1');
        $stmt->execute([strtolower($email), self::emailKey($email)]);

        return $stmt->fetchColumn() !== false;
    }

    // ---- Users ----

    public function findUserById(int $userId): ?array
    {
        $stmt = $this->db->prepare('SELECT ' . self::USER_COLUMNS . ' FROM users WHERE user_id = ?');
        $stmt->bindValue(1, $userId, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetch() ?: null;
    }

    /** Case-insensitive, so "Sam" and "sam" are the same account. */
    public function findUserByName(string $username): ?array
    {
        $stmt = $this->db->prepare('SELECT ' . self::USER_COLUMNS . ' FROM users WHERE username = ? COLLATE NOCASE');
        $stmt->execute([$username]);

        return $stmt->fetch() ?: null;
    }

    public function findUserByEmail(string $email): ?array
    {
        $stmt = $this->db->prepare('SELECT ' . self::USER_COLUMNS . ' FROM users WHERE email = ?');
        $stmt->execute([strtolower($email)]);

        return $stmt->fetch() ?: null;
    }

    /**
     * A new account whose email has just been confirmed with a sign-up code. Throws a
     * PDOException if the username (in any case) or the email was taken in the meantime.
     */
    public function createUser(string $username, string $email, string $passwordHash): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO users (username, username_key, email, email_key, password_hash, email_verified_at)
             VALUES (:u, lower(:u), :e, :ek, :p, CURRENT_TIMESTAMP)'
        );
        $stmt->execute([':u' => $username, ':e' => strtolower($email), ':ek' => self::emailKey($email), ':p' => $passwordHash]);

        return (int) $this->db->lastInsertId();
    }

    /**
     * New password from a reset link. Following the emailed link also proves the
     * email is theirs. Bumping session_version signs the account out of every browser.
     */
    public function setPassword(int $userId, string $passwordHash): void
    {
        $stmt = $this->db->prepare(
            'UPDATE users SET password_hash = ?, failed_logins = 0, locked_until = 0,
                 email_verified_at = COALESCE(email_verified_at, CURRENT_TIMESTAMP),
                 session_version = session_version + 1
             WHERE user_id = ?'
        );
        $stmt->bindValue(1, $passwordHash);
        $stmt->bindValue(2, $userId, PDO::PARAM_INT);
        $stmt->execute();

        $delete = $this->db->prepare('DELETE FROM password_resets WHERE user_id = ?');
        $delete->bindValue(1, $userId, PDO::PARAM_INT);
        $delete->execute();
    }

    /**
     * A new password chosen by a signed-in account (settings page). Unlike a reset it
     * proves nothing about the email, so email_verified_at is left alone. Bumping
     * session_version signs every other browser out; the caller signs this one back in.
     */
    public function changePassword(int $userId, string $passwordHash): void
    {
        $stmt = $this->db->prepare(
            'UPDATE users SET password_hash = ?, failed_logins = 0, locked_until = 0, session_version = session_version + 1
             WHERE user_id = ?'
        );
        $stmt->bindValue(1, $passwordHash);
        $stmt->bindValue(2, $userId, PDO::PARAM_INT);
        $stmt->execute();

        $delete = $this->db->prepare('DELETE FROM password_resets WHERE user_id = ?');
        $delete->bindValue(1, $userId, PDO::PARAM_INT);
        $delete->execute();
    }

    public function updatePasswordHash(int $userId, string $passwordHash): void
    {
        $stmt = $this->db->prepare('UPDATE users SET password_hash = ? WHERE user_id = ?');
        $stmt->bindValue(1, $passwordHash);
        $stmt->bindValue(2, $userId, PDO::PARAM_INT);
        $stmt->execute();
    }

    // ---- Settings: change email, delete account ----

    /** Starts (or replaces) the account's pending email change. */
    public function startEmailChange(int $userId, string $newEmail, string $codeHash, int $ttlSeconds): void
    {
        $stmt = $this->db->prepare(
            'INSERT OR REPLACE INTO email_changes (user_id, new_email, code_hash, attempts, sent_at, expires_at)
             VALUES (:id, :email, :code, 0, :now, :expires)'
        );
        $stmt->bindValue(':id', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':email', strtolower($newEmail));
        $stmt->bindValue(':code', $codeHash);
        $stmt->bindValue(':now', time(), PDO::PARAM_INT);
        $stmt->bindValue(':expires', time() + $ttlSeconds, PDO::PARAM_INT);
        $stmt->execute();
    }

    /** @return array{new_email: string, code_hash: string, attempts: int, sent_at: int, expires_at: int}|null */
    public function emailChange(int $userId): ?array
    {
        $stmt = $this->db->prepare('SELECT new_email, code_hash, attempts, sent_at, expires_at FROM email_changes WHERE user_id = ?');
        $stmt->bindValue(1, $userId, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch();

        return $row === false ? null : [
            'new_email' => (string) $row['new_email'],
            'code_hash' => (string) $row['code_hash'],
            'attempts' => (int) $row['attempts'],
            'sent_at' => (int) $row['sent_at'],
            'expires_at' => (int) $row['expires_at'],
        ];
    }

    public function recordWrongEmailCode(int $userId): void
    {
        $stmt = $this->db->prepare('UPDATE email_changes SET attempts = attempts + 1 WHERE user_id = ?');
        $stmt->bindValue(1, $userId, PDO::PARAM_INT);
        $stmt->execute();
    }

    public function cancelEmailChange(int $userId): void
    {
        $stmt = $this->db->prepare('DELETE FROM email_changes WHERE user_id = ?');
        $stmt->bindValue(1, $userId, PDO::PARAM_INT);
        $stmt->execute();
    }

    /**
     * Puts the confirmed address on the account and ends the pending change. Throws a PDOException
     * if another account took the address (or an alias of it) in the meantime.
     */
    public function applyEmailChange(int $userId, string $newEmail): void
    {
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare(
                'UPDATE users SET email = ?, email_key = ?, email_verified_at = CURRENT_TIMESTAMP WHERE user_id = ?'
            );
            $stmt->bindValue(1, strtolower($newEmail));
            $stmt->bindValue(2, self::emailKey($newEmail));
            $stmt->bindValue(3, $userId, PDO::PARAM_INT);
            $stmt->execute();
            $this->cancelEmailChange($userId);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** True when ANOTHER account uses this address or an alias of it. */
    public function emailTakenByOther(string $email, int $userId): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM users WHERE (email = ? OR email_key = ?) AND user_id <> ? LIMIT 1');
        $stmt->bindValue(1, strtolower($email));
        $stmt->bindValue(2, self::emailKey($email));
        $stmt->bindValue(3, $userId, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchColumn() !== false;
    }

    /** Removes the account row. Its reset tokens and pending email change go with it (ON DELETE CASCADE). */
    public function deleteUser(int $userId): void
    {
        $stmt = $this->db->prepare('DELETE FROM users WHERE user_id = ?');
        $stmt->bindValue(1, $userId, PDO::PARAM_INT);
        $stmt->execute();
    }

    // ---- Admin portal (modules/admin/UsersController) ----

    /**
     * Accounts for the admin list, newest first. $search matches part of the username or email.
     * Never returns password hashes.
     *
     * @return list<array<string, mixed>>
     */
    public function listUsers(string $search = '', int $limit = 100): array
    {
        $like = '%' . addcslashes(strtolower(trim($search)), '\\%_') . '%';
        $stmt = $this->db->prepare(
            "SELECT user_id, username, email, email_verified_at, failed_logins, locked_until, created_at,
                    (password_hash IS NULL) AS legacy
             FROM users
             WHERE :s = '%%' OR lower(username) LIKE :s ESCAPE '\\' OR lower(COALESCE(email, '')) LIKE :s ESCAPE '\\'
             ORDER BY user_id DESC LIMIT :n"
        );
        $stmt->bindValue(':s', $like);
        $stmt->bindValue(':n', $limit, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll();
    }

    public function countUsers(): int
    {
        return (int) $this->db->query('SELECT COUNT(*) FROM users')->fetchColumn();
    }

    /** Clears a lockout and the failed-sign-in count. */
    public function unlockUser(int $userId): void
    {
        $stmt = $this->db->prepare('UPDATE users SET failed_logins = 0, locked_until = 0 WHERE user_id = ?');
        $stmt->bindValue(1, $userId, PDO::PARAM_INT);
        $stmt->execute();
    }

    /** Signs the account out of every browser (Auth::valid() compares session_version). */
    public function signOutEverywhere(int $userId): void
    {
        $stmt = $this->db->prepare('UPDATE users SET session_version = session_version + 1 WHERE user_id = ?');
        $stmt->bindValue(1, $userId, PDO::PARAM_INT);
        $stmt->execute();
    }

    /** Counts a failed sign-in; locks the account for $lockSeconds after $maxFailures in a row. */
    public function recordFailedLogin(int $userId, int $maxFailures, int $lockSeconds): void
    {
        $stmt = $this->db->prepare(
            'UPDATE users SET failed_logins = failed_logins + 1,
                 locked_until = CASE WHEN failed_logins + 1 >= :max THEN :until ELSE locked_until END
             WHERE user_id = :id'
        );
        $stmt->bindValue(':max', $maxFailures, PDO::PARAM_INT);
        $stmt->bindValue(':until', time() + $lockSeconds, PDO::PARAM_INT);
        $stmt->bindValue(':id', $userId, PDO::PARAM_INT);
        $stmt->execute();
    }

    public function clearFailedLogins(int $userId): void
    {
        $stmt = $this->db->prepare('UPDATE users SET failed_logins = 0, locked_until = 0 WHERE user_id = ?');
        $stmt->bindValue(1, $userId, PDO::PARAM_INT);
        $stmt->execute();
    }

    // ---- Sign-ups waiting for their emailed code ----

    /**
     * Starts a sign-up. Any other pending sign-up for the same email is
     * replaced, and expired ones are cleared out.
     */
    public function createSignup(string $username, string $email, string $passwordHash, string $codeHash, int $ttlSeconds): int
    {
        $email = strtolower($email);
        $this->deleteExpiredSignups();
        $this->db->prepare('DELETE FROM signups WHERE email = ?')->execute([$email]);

        $stmt = $this->db->prepare(
            'INSERT INTO signups (username, email, password_hash, code_hash, sent_at, expires_at)
             VALUES (:username, :email, :hash, :code, :now, :expires)'
        );
        $stmt->bindValue(':username', $username);
        $stmt->bindValue(':email', $email);
        $stmt->bindValue(':hash', $passwordHash);
        $stmt->bindValue(':code', $codeHash);
        $stmt->bindValue(':now', time(), PDO::PARAM_INT);
        $stmt->bindValue(':expires', time() + $ttlSeconds, PDO::PARAM_INT);
        $stmt->execute();

        return (int) $this->db->lastInsertId();
    }

    /** The pending sign-up, expired or not (the caller says which). */
    public function signup(int $signupId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT signup_id, username, email, password_hash, code_hash, attempts, sends, sent_at, expires_at
             FROM signups WHERE signup_id = ?'
        );
        $stmt->bindValue(1, $signupId, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetch() ?: null;
    }

    /** When a sign-up code was last emailed to this address, if one is pending. */
    public function lastCodeSentTo(string $email): ?int
    {
        $stmt = $this->db->prepare('SELECT MAX(sent_at) FROM signups WHERE email = ?');
        $stmt->execute([strtolower($email)]);
        $sentAt = $stmt->fetchColumn();

        return $sentAt === null || $sentAt === false ? null : (int) $sentAt;
    }

    public function recordWrongCode(int $signupId): void
    {
        $stmt = $this->db->prepare('UPDATE signups SET attempts = attempts + 1 WHERE signup_id = ?');
        $stmt->bindValue(1, $signupId, PDO::PARAM_INT);
        $stmt->execute();
    }

    /** A fresh code for the same sign-up: wrong guesses start again from zero. */
    public function replaceCode(int $signupId, string $codeHash, int $ttlSeconds): void
    {
        $stmt = $this->db->prepare(
            'UPDATE signups SET code_hash = :code, attempts = 0, sends = sends + 1, sent_at = :now, expires_at = :expires
             WHERE signup_id = :id'
        );
        $stmt->bindValue(':code', $codeHash);
        $stmt->bindValue(':now', time(), PDO::PARAM_INT);
        $stmt->bindValue(':expires', time() + $ttlSeconds, PDO::PARAM_INT);
        $stmt->bindValue(':id', $signupId, PDO::PARAM_INT);
        $stmt->execute();
    }

    public function deleteSignup(int $signupId): void
    {
        $stmt = $this->db->prepare('DELETE FROM signups WHERE signup_id = ?');
        $stmt->bindValue(1, $signupId, PDO::PARAM_INT);
        $stmt->execute();
    }

    public function deleteExpiredSignups(): void
    {
        $stmt = $this->db->prepare('DELETE FROM signups WHERE expires_at < ?');
        $stmt->bindValue(1, time(), PDO::PARAM_INT);
        $stmt->execute();
    }

    // ---- Password resets ----

    /** Stores a new reset token (hashed), replacing any older ones for the user. */
    public function createReset(int $userId, string $tokenHash, int $ttlSeconds): void
    {
        $delete = $this->db->prepare('DELETE FROM password_resets WHERE user_id = ? OR expires_at < ?');
        $delete->bindValue(1, $userId, PDO::PARAM_INT);
        $delete->bindValue(2, time(), PDO::PARAM_INT);
        $delete->execute();

        $stmt = $this->db->prepare('INSERT INTO password_resets (token_hash, user_id, expires_at, created_at) VALUES (?, ?, ?, ?)');
        $stmt->bindValue(1, $tokenHash);
        $stmt->bindValue(2, $userId, PDO::PARAM_INT);
        $stmt->bindValue(3, time() + $ttlSeconds, PDO::PARAM_INT);
        $stmt->bindValue(4, time(), PDO::PARAM_INT);
        $stmt->execute();
    }

    public function recentResetExists(int $userId, int $withinSeconds): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM password_resets WHERE user_id = ? AND created_at > ?');
        $stmt->bindValue(1, $userId, PDO::PARAM_INT);
        $stmt->bindValue(2, time() - $withinSeconds, PDO::PARAM_INT);
        $stmt->execute();

        return (bool) $stmt->fetchColumn();
    }

    /** The user id a valid, unexpired token belongs to. */
    public function userIdForReset(string $tokenHash): ?int
    {
        $stmt = $this->db->prepare('SELECT user_id FROM password_resets WHERE token_hash = ? AND expires_at > ?');
        $stmt->bindValue(1, $tokenHash);
        $stmt->bindValue(2, time(), PDO::PARAM_INT);
        $stmt->execute();
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    // ---- One-time import of the tier list's accounts ----

    public function imported(string $name): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM imports WHERE name = ?');
        $stmt->execute([$name]);

        return (bool) $stmt->fetchColumn();
    }

    /**
     * Copies the accounts from tierlist.sqlite, keeping their user_id (the tier
     * list's lists and uploads are keyed by it), the first time account.sqlite
     * is opened. Runs before any sign-in or sign-up can happen, so a new account
     * can never be given the id of an old one: copying the ids also moves the
     * AUTOINCREMENT counter past them. Accounts that never got a password are
     * copied too, inert: they can't log in or be claimed, and their names and
     * ids stay taken (a new account must never inherit their lists or uploads). This is the one place the account module
     * reads another module's database. It only reads, and it runs once.
     *
     * @param PDO|null $tierlist null when there is no tier list database
     * @return int how many accounts were copied
     */
    public function importLegacyUsers(?PDO $tierlist): int
    {
        // IMMEDIATE takes the write lock first, so two first requests can't both import.
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            if ($this->imported(self::LEGACY_IMPORT)) {
                $this->db->exec('COMMIT');
                return 0;
            }

            $rows = $tierlist === null ? [] : $tierlist->query(
                'SELECT user_id, username, email, password_hash, failed_logins, locked_until, created_at FROM users ORDER BY user_id'
            )->fetchAll(PDO::FETCH_ASSOC);

            $insert = $this->db->prepare(
                'INSERT INTO users (user_id, username, email, password_hash, failed_logins, locked_until, created_at)
                 VALUES (:id, :username, :email, :hash, :failed, :locked, COALESCE(:created, CURRENT_TIMESTAMP))'
            );
            foreach ($rows as $row) {
                $insert->bindValue(':id', (int) $row['user_id'], PDO::PARAM_INT);
                $insert->bindValue(':username', (string) $row['username']);
                $insert->bindValue(':email', $row['email'] === null ? null : strtolower((string) $row['email']));
                $insert->bindValue(':hash', $row['password_hash']);
                $insert->bindValue(':failed', (int) $row['failed_logins'], PDO::PARAM_INT);
                $insert->bindValue(':locked', (int) $row['locked_until'], PDO::PARAM_INT);
                $insert->bindValue(':created', $row['created_at']);
                $insert->execute();
            }

            $done = $this->db->prepare('INSERT INTO imports (name, done_at) VALUES (?, ?)');
            $done->bindValue(1, self::LEGACY_IMPORT);
            $done->bindValue(2, time(), PDO::PARAM_INT);
            $done->execute();

            $this->db->exec('COMMIT');
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }

        return count($rows);
    }
}
