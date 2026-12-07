<?php

declare(strict_types=1);

namespace Modules\Tierlist;

use Core\Db;
use Core\HttpException;
use PDO;

/**
 * Data access for the tier list module. Every method that takes a list ID
 * also takes the current user's ID and only touches lists that user owns.
 */
final class Store
{
    public const TIERS = ['S', 'A', 'B', 'C', 'D'];   // 'L' (unranked) is stored as NULL

    private PDO $db;

    public function __construct()
    {
        $this->db = Db::module('tierlist');
    }

    // ---- Users ----

    private const USER_COLUMNS = 'user_id, username, email, password_hash, failed_logins, locked_until, session_version';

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

    public function createUser(string $username, string $email, string $passwordHash): int
    {
        // home_directory is a legacy NOT NULL column; files are stored by user ID now
        $stmt = $this->db->prepare("INSERT INTO users (username, home_directory, email, password_hash) VALUES (?, '', ?, ?)");
        $stmt->execute([$username, strtolower($email), $passwordHash]);

        return (int) $this->db->lastInsertId();
    }

    public function findUserById(int $userId): ?array
    {
        $stmt = $this->db->prepare('SELECT ' . self::USER_COLUMNS . ' FROM users WHERE user_id = ?');
        $stmt->execute([$userId]);

        return $stmt->fetch() ?: null;
    }

    /**
     * Accounts that never received a password. Registration will not claim
     * these; they are removed by bin/delete-legacy-users.php.
     *
     * @return list<array{user_id: int, username: string}>
     */
    public function passwordlessUsers(): array
    {
        $rows = $this->db->query(
            'SELECT user_id, username FROM users WHERE password_hash IS NULL ORDER BY user_id'
        )->fetchAll();

        return array_map(static fn (array $row): array => [
            'user_id' => (int) $row['user_id'],
            'username' => (string) $row['username'],
        ], $rows);
    }

    /**
     * Deletes one password-less account. Lists, showdowns and reset tokens
     * go with it (ON DELETE CASCADE). Returns false when the account is
     * missing or already has a password, and does not touch that row.
     */
    public function deletePasswordless(int $userId): bool
    {
        $stmt = $this->db->prepare('DELETE FROM users WHERE user_id = ? AND password_hash IS NULL');
        $stmt->execute([$userId]);

        return $stmt->rowCount() === 1;
    }

    /** New password. Bumping session_version signs the account out of every browser. */
    public function setPassword(int $userId, string $passwordHash): void
    {
        $stmt = $this->db->prepare(
            'UPDATE users SET password_hash = ?, failed_logins = 0, locked_until = 0, session_version = session_version + 1 WHERE user_id = ?'
        );
        $stmt->execute([$passwordHash, $userId]);
        $this->db->prepare('DELETE FROM password_resets WHERE user_id = ?')->execute([$userId]);
    }

    public function updatePasswordHash(int $userId, string $passwordHash): void
    {
        $this->db->prepare('UPDATE users SET password_hash = ? WHERE user_id = ?')->execute([$passwordHash, $userId]);
    }

    /** Counts a failed sign-in; locks the account for $lockSeconds after $maxFailures in a row. */
    public function recordFailedLogin(int $userId, int $maxFailures, int $lockSeconds): void
    {
        $this->db->prepare(
            'UPDATE users SET failed_logins = failed_logins + 1,
                 locked_until = CASE WHEN failed_logins + 1 >= CAST(? AS INTEGER) THEN CAST(? AS INTEGER) ELSE locked_until END
             WHERE user_id = ?'
        )->execute([$maxFailures, time() + $lockSeconds, $userId]);
    }

    public function clearFailedLogins(int $userId): void
    {
        $this->db->prepare('UPDATE users SET failed_logins = 0, locked_until = 0 WHERE user_id = ?')->execute([$userId]);
    }

    // ---- Password resets ----

    /** Stores a new reset token (hashed), replacing any older ones for the user. */
    public function createReset(int $userId, string $tokenHash, int $ttlSeconds): void
    {
        $this->db->prepare('DELETE FROM password_resets WHERE user_id = ? OR expires_at < ?')->execute([$userId, time()]);
        $this->db->prepare('INSERT INTO password_resets (token_hash, user_id, expires_at, created_at) VALUES (?, ?, ?, ?)')
            ->execute([$tokenHash, $userId, time() + $ttlSeconds, time()]);
    }

    public function recentResetExists(int $userId, int $withinSeconds): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM password_resets WHERE user_id = ? AND created_at > ?');
        $stmt->execute([$userId, time() - $withinSeconds]);

        return (bool) $stmt->fetchColumn();
    }

    /** The user id a valid, unexpired token belongs to. */
    public function userIdForReset(string $tokenHash): ?int
    {
        $stmt = $this->db->prepare('SELECT user_id FROM password_resets WHERE token_hash = ? AND expires_at > ?');
        $stmt->execute([$tokenHash, time()]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    public static function uploadDir(int $userId): string
    {
        return STORAGE_ROOT . '/uploads/tierlist/' . $userId;
    }

    // ---- Lists ----

    public function listsForUser(int $userId): array
    {
        $stmt = $this->db->prepare('SELECT list_id, list_name FROM lists WHERE user_id = ? ORDER BY created_at, list_id');
        $stmt->execute([$userId]);

        return $stmt->fetchAll();
    }

    /** The list if this user owns it; otherwise a 404 (same answer whether it exists or not). */
    public function ownedList(int $listId, int $userId): array
    {
        $stmt = $this->db->prepare('SELECT list_id, list_name FROM lists WHERE list_id = ? AND user_id = ?');
        $stmt->execute([$listId, $userId]);
        $list = $stmt->fetch();

        if (!$list) {
            throw new HttpException(404, 'List not found');
        }

        return $list;
    }

    public function createList(int $userId, string $name): int
    {
        $stmt = $this->db->prepare('INSERT INTO lists (user_id, list_name) VALUES (?, ?)');
        $stmt->execute([$userId, $name]);

        return (int) $this->db->lastInsertId();
    }

    public function renameList(int $listId, int $userId, string $name): void
    {
        $this->ownedList($listId, $userId);
        $this->assertUnlocked($listId);

        $stmt = $this->db->prepare('UPDATE lists SET list_name = ? WHERE list_id = ? AND user_id = ?');
        $stmt->execute([$name, $listId, $userId]);
    }

    /** Deletes the list, its file records (via ON DELETE CASCADE) and the files on disk. */
    public function deleteList(int $listId, int $userId): void
    {
        $this->ownedList($listId, $userId);
        $this->assertUnlocked($listId);
        $files = $this->fileNames($listId);

        $stmt = $this->db->prepare('DELETE FROM lists WHERE list_id = ? AND user_id = ?');
        $stmt->execute([$listId, $userId]);

        $this->unlinkFiles($userId, $files);
    }

    // ---- Files ----

    public function addFile(int $listId, string $fileName): void
    {
        $stmt = $this->db->prepare('INSERT INTO list_files (list_id, file_name) VALUES (?, ?)');
        $stmt->execute([$listId, $fileName]);
    }

    /** @return list<string> */
    public function fileNames(int $listId): array
    {
        $stmt = $this->db->prepare('SELECT file_name FROM list_files WHERE list_id = ?');
        $stmt->execute([$listId]);

        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    /** Removes the named files from an owned list and from disk. Returns how many were removed. */
    public function deleteFiles(int $listId, int $userId, array $fileNames): int
    {
        $this->ownedList($listId, $userId);
        $this->assertUnlocked($listId);
        $fileNames = array_values(array_intersect($this->fileNames($listId), $fileNames));
        if ($fileNames === []) {
            return 0;
        }

        $placeholders = implode(',', array_fill(0, count($fileNames), '?'));
        $stmt = $this->db->prepare("DELETE FROM list_files WHERE list_id = ? AND file_name IN ($placeholders)");
        $stmt->execute([$listId, ...$fileNames]);

        $this->unlinkFiles($userId, $fileNames);

        return $stmt->rowCount();
    }

    /** Whether this user has a file with this name in any of their lists. */
    public function userOwnsFile(int $userId, string $fileName): bool
    {
        $stmt = $this->db->prepare(
            'SELECT 1 FROM list_files f JOIN lists l ON l.list_id = f.list_id WHERE l.user_id = ? AND f.file_name = ? LIMIT 1'
        );
        $stmt->execute([$userId, $fileName]);

        return (bool) $stmt->fetchColumn();
    }

    // ---- Tiers ----

    /** @return array{S: list<string>, A: list<string>, B: list<string>, C: list<string>, D: list<string>, L: list<string>} */
    public function tierData(int $listId): array
    {
        $tiers = array_fill_keys([...self::TIERS, 'L'], []);

        $stmt = $this->db->prepare('SELECT file_name, file_tier FROM list_files WHERE list_id = ? ORDER BY file_id');
        $stmt->execute([$listId]);

        foreach ($stmt->fetchAll() as $row) {
            $tier = in_array($row['file_tier'], self::TIERS, true) ? $row['file_tier'] : 'L';
            $tiers[$tier][] = $row['file_name'];
        }

        return $tiers;
    }

    /** @param array<string, list<string>> $tierData tier letter => file names */
    public function saveTiers(int $listId, array $tierData): int
    {
        $this->assertUnlocked($listId);
        $stmt = $this->db->prepare('UPDATE list_files SET file_tier = ? WHERE list_id = ? AND file_name = ?');
        $updated = 0;

        $this->db->beginTransaction();
        try {
            foreach ($tierData as $tier => $fileNames) {
                $value = in_array($tier, self::TIERS, true) ? $tier : null;
                foreach ($fileNames as $fileName) {
                    $stmt->execute([$value, $listId, $fileName]);
                    $updated += $stmt->rowCount();
                }
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        return $updated;
    }

    // ---- Final Showdown lock ----

    /** Room code of the list's open Final Showdown, or null. */
    public function openShowdownCode(int $listId): ?string
    {
        $stmt = $this->db->prepare("SELECT room_code FROM showdowns WHERE list_id = ? AND status = 'open'");
        $stmt->execute([$listId]);
        $code = $stmt->fetchColumn();

        return $code === false ? null : (string) $code;
    }

    /** Lists can't be changed while a Final Showdown is running over them. */
    public function assertUnlocked(int $listId): void
    {
        if ($this->openShowdownCode($listId) !== null) {
            throw new HttpException(409, 'A Final Showdown is in progress. The list cannot be edited until it ends.');
        }
    }

    // ---- Change detection (multi-instance sync) ----

    /**
     * A fingerprint of everything the editor shows for a list (name, files,
     * tiers). Computed from the data rather than stored, so every write path
     * changes it without needing to remember to bump a counter.
     */
    public function listRevision(int $listId): string
    {
        $stmt = $this->db->prepare(
            'SELECT l.list_name, f.file_id, f.file_name, f.file_tier FROM lists l
             LEFT JOIN list_files f ON f.list_id = l.list_id WHERE l.list_id = ? ORDER BY f.file_id'
        );
        $stmt->execute([$listId]);

        // The showdown code is included so editors notice one starting or ending
        return md5(json_encode([$stmt->fetchAll(PDO::FETCH_NUM), $this->openShowdownCode($listId)]));
    }

    /** Fingerprint of a user's set of lists (ids and names), for the dashboard. */
    public function listsRevision(int $userId): string
    {
        return md5(json_encode($this->listsForUser($userId)));
    }

    public function resetTiers(int $listId): void
    {
        $this->assertUnlocked($listId);
        $stmt = $this->db->prepare('UPDATE list_files SET file_tier = NULL WHERE list_id = ?');
        $stmt->execute([$listId]);
    }

    private function unlinkFiles(int $userId, array $fileNames): void
    {
        $dir = self::uploadDir($userId);
        foreach ($fileNames as $fileName) {
            $path = $dir . '/' . basename($fileName);
            if (is_file($path)) {
                @unlink($path);
            }
        }
    }
}
