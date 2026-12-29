<?php

declare(strict_types=1);

namespace Modules\Tierlist;

use Core\Db;
use Core\HttpException;
use PDO;

/**
 * Data access for the tier list module. Every method that takes a list ID
 * also takes the current user's ID and only touches lists that user owns.
 * sharedList() is the one way in without an account: by a list's share token.
 */
final class Store
{
    /** The most files one list can hold. Nothing else limits it, so this is only here to stop the absurd. */
    public const MAX_FILES_PER_LIST = 500;

    public const TIERS = ['S', 'A', 'B', 'C', 'D'];   // 'L' (unranked) is stored as NULL

    private PDO $db;

    public function __construct()
    {
        $this->db = Db::module('tierlist');
    }

    // ---- Legacy password-less rows ----

    /**
     * Rows in this database's own users table that never received a password.
     * Accounts live in account.sqlite now and these were not copied there; they
     * are removed by bin/delete-legacy-users.php.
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
     * Deletes one password-less row. Lists, showdowns and reset tokens go with
     * it (ON DELETE CASCADE). Returns false when the row is missing or has a
     * password, and does not touch it.
     */
    public function deletePasswordless(int $userId): bool
    {
        $stmt = $this->db->prepare('DELETE FROM users WHERE user_id = ? AND password_hash IS NULL');
        $stmt->bindValue(1, $userId, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->rowCount() === 1;
    }

    /** Whether a stored file is a video, by the extension Upload::store() gave it. */
    public static function isVideo(string $fileName): bool
    {
        return in_array(strtolower(pathinfo($fileName, PATHINFO_EXTENSION)), ['mp4', 'webm', 'ogv', 'ogg', 'mov'], true);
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

    /**
     * Accounts live in account.sqlite (modules/account). This database keeps a
     * row per account in its own users table only because lists.user_id has a
     * foreign key to it; the row is added the first time an account makes a list.
     * Accounts from before the move already have theirs, with the same id.
     */
    public function createList(int $userId, string $username, string $name): int
    {
        $member = $this->db->prepare("INSERT OR IGNORE INTO users (user_id, username, home_directory) VALUES (?, ?, '')");
        $member->bindValue(1, $userId, PDO::PARAM_INT);
        $member->bindValue(2, $username);
        $member->execute();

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

    /**
     * Everything an account owns here, for account deletion: its lists (their file records and
     * showdowns go with them), the uploaded files and thumbnails on disk, and its row in this
     * database's own users table. Ignores showdown locks: the account is going away.
     */
    public function deleteAllForUser(int $userId): void
    {
        $stmt = $this->db->prepare('SELECT list_id FROM lists WHERE user_id = ?');
        $stmt->bindValue(1, $userId, PDO::PARAM_INT);
        $stmt->execute();
        $names = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $listId) {
            $names = array_merge($names, $this->fileNames((int) $listId));
        }

        $this->db->beginTransaction();
        try {
            foreach (['DELETE FROM lists WHERE user_id = ?', 'DELETE FROM users WHERE user_id = ?'] as $sql) {
                $delete = $this->db->prepare($sql);
                $delete->bindValue(1, $userId, PDO::PARAM_INT);
                $delete->execute();
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        $this->unlinkFiles($userId, $names);
        // Whatever is left of the account's upload folder (stray files, the thumbnails folder).
        $dir = self::uploadDir($userId);
        if (is_dir($dir)) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $item) {
                $item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
            }
            @rmdir($dir);
        }
    }

    // ---- Share link ----

    /** Turns the list's share link on and returns its token. A list that is already shared keeps the one it has. */
    public function share(int $listId, int $userId): string
    {
        $this->ownedList($listId, $userId);
        $stmt = $this->db->prepare('UPDATE lists SET share_token = ? WHERE list_id = ? AND user_id = ? AND share_token IS NULL');
        $stmt->execute([bin2hex(random_bytes(16)), $listId, $userId]);

        return (string) $this->shareToken($listId, $userId);
    }

    /** Turns the share link off. The token is gone for good: sharing again makes a new one. */
    public function unshare(int $listId, int $userId): void
    {
        $this->ownedList($listId, $userId);
        $stmt = $this->db->prepare('UPDATE lists SET share_token = NULL WHERE list_id = ? AND user_id = ?');
        $stmt->execute([$listId, $userId]);
    }

    /** The list's share token, for its owner; null when it isn't shared. */
    public function shareToken(int $listId, int $userId): ?string
    {
        $stmt = $this->db->prepare('SELECT share_token FROM lists WHERE list_id = ? AND user_id = ?');
        $stmt->execute([$listId, $userId]);
        $token = $stmt->fetchColumn();

        return is_string($token) ? $token : null;
    }

    /** The list a share token opens, for anyone who has it, or null. @return array{list_id: int, list_name: string, user_id: int, share_token: string}|null */
    public function sharedList(string $token): ?array
    {
        $stmt = $this->db->prepare('SELECT list_id, list_name, user_id, share_token FROM lists WHERE share_token = ?');
        $stmt->execute([$token]);

        return $stmt->fetch() ?: null;
    }

    // ---- Files ----

    /** @param string $originalName the name the file had when it was uploaded (cleaned by cleanOriginalName()) */
    public function addFile(int $listId, string $fileName, string $originalName = ''): void
    {
        $stmt = $this->db->prepare('INSERT INTO list_files (list_id, file_name, original_name) VALUES (?, ?, ?)');
        $stmt->execute([$listId, $fileName, $originalName === '' ? null : $originalName]);
    }

    /** A client-supplied file name made safe to store and show: no path, no control characters, at most 255 characters. */
    public static function cleanOriginalName(string $name): string
    {
        $name = preg_replace('/[\x00-\x1f\x7f]+/', ' ', $name) ?? '';
        $parts = preg_split('~[/\x5c]~', trim($name)) ?: [''];

        return mb_substr(trim((string) end($parts)), 0, 255);
    }

    /** Uploaded names by stored file name, for the files that have one. @return array<string, string> */
    public function originalNames(int $listId): array
    {
        $stmt = $this->db->prepare('SELECT file_name, original_name FROM list_files WHERE list_id = ? AND original_name IS NOT NULL');
        $stmt->execute([$listId]);

        return $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    /** Every uploaded file with its owner, for bin/make-thumbnails.php. @return list<array{user_id: int, file_name: string}> */
    public function allFiles(): array
    {
        $rows = $this->db->query('SELECT l.user_id, f.file_name FROM list_files f JOIN lists l ON l.list_id = f.list_id ORDER BY f.file_id')->fetchAll();

        return array_map(static fn (array $r): array => ['user_id' => (int) $r['user_id'], 'file_name' => (string) $r['file_name']], $rows);
    }

    public function fileCount(int $listId): int
    {
        $stmt = $this->db->prepare('SELECT COUNT(*) FROM list_files WHERE list_id = ?');
        $stmt->execute([$listId]);

        return (int) $stmt->fetchColumn();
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

    // ---- Room lock ----

    /** The list's open room (Final Showdown or group vote) and its host page, or null. @return array{code: string, kind: string, path: string}|null */
    public function openRoom(int $listId): ?array
    {
        $stmt = $this->db->prepare("SELECT room_code, kind FROM showdowns WHERE list_id = ? AND status = 'open'");
        $stmt->execute([$listId]);
        $room = $stmt->fetch();

        return $room === false ? null : [
            'code' => (string) $room['room_code'],
            'kind' => (string) $room['kind'],
            'path' => "/tierlist/lists/$listId/" . ($room['kind'] === TierVoteStore::KIND ? 'vote' : 'showdown'),
        ];
    }

    /** Lists can't be changed while a Final Showdown or group vote is running over them. */
    public function assertUnlocked(int $listId): void
    {
        $room = $this->openRoom($listId);
        if ($room !== null) {
            throw new HttpException(409, ($room['kind'] === TierVoteStore::KIND ? 'A group vote' : 'A Final Showdown')
                . ' is in progress. The list cannot be edited until it ends.');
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

        // The open room is included so editors notice one starting or ending
        return md5(json_encode([$stmt->fetchAll(PDO::FETCH_NUM), $this->openRoom($listId)]));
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
            Thumbnail::delete($userId, $fileName);
        }
    }
}
