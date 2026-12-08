<?php

declare(strict_types=1);

namespace Modules\Feedback;

use Core\Db;
use PDO;

/** Feedback rows, their attachments, and the "N unread" reminder state. */
final class Store
{
    /** Send a reminder email when this many submissions are unread. */
    public const REMINDER_THRESHOLD = 5;

    public const STATUSES = ['new', 'triaged', 'closed'];

    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Db::module('feedback');
    }

    public function db(): PDO
    {
        return $this->db;
    }

    /** @param array<string, mixed> $s output of Submission::validate() */
    public function add(array $s, string $ipHash, ?int $now = null, ?int $keyId = null): int
    {
        $this->db->prepare(
            'INSERT INTO feedback (product, version, client, type, summary, message, steps, expected, actual,
                contact_email, app_build, platform, os, locale, active_screen, open_modules, custom,
                schema_version, ip_hash, created_at, key_id)
             VALUES (:product, :version, :client, :type, :summary, :message, :steps, :expected, :actual,
                :contact_email, :app_build, :platform, :os, :locale, :active_screen, :open_modules, :custom,
                :schema_version, :ip_hash, :created_at, :key_id)'
        )->execute([
            'product' => $s['product'], 'version' => $s['version'], 'client' => $s['client'], 'type' => $s['type'],
            'summary' => $s['summary'], 'message' => $s['message'], 'steps' => $s['steps'],
            'expected' => $s['expected'], 'actual' => $s['actual'], 'contact_email' => $s['contact_email'],
            'app_build' => $s['app_build'], 'platform' => $s['platform'], 'os' => $s['os'],
            'locale' => $s['locale'], 'active_screen' => $s['active_screen'],
            'open_modules' => json_encode($s['open_modules'], JSON_THROW_ON_ERROR),
            'custom' => json_encode((object) $s['custom'], JSON_THROW_ON_ERROR),
            'schema_version' => $s['schema_version'], 'ip_hash' => $ipHash, 'created_at' => $now ?? time(), 'key_id' => $keyId,
        ]);

        return (int) $this->db->lastInsertId();
    }

    public function addAttachment(int $feedbackId, string $kind, string $originalName, string $storedName, string $mime, int $size): void
    {
        $this->db->prepare(
            'INSERT INTO feedback_attachments (feedback_id, kind, original_name, stored_name, mime, size)
             VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([$feedbackId, $kind, mb_substr($originalName, 0, 200), $storedName, $mime, $size]);
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM feedback WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /** @return list<array<string, mixed>> */
    public function attachments(int $feedbackId): array
    {
        $stmt = $this->db->prepare('SELECT * FROM feedback_attachments WHERE feedback_id = ? ORDER BY id');
        $stmt->execute([$feedbackId]);

        return $stmt->fetchAll();
    }

    /** @return array<string, mixed>|null attachment joined with its feedback id, or null */
    public function attachment(int $id): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM feedback_attachments WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /**
     * @param array{product?:string, status?:string, unread?:bool, q?:string} $filter
     * @return list<array<string, mixed>>
     */
    public function list(array $filter, int $limit = 100): array
    {
        [$where, $args] = $this->where($filter);
        $stmt = $this->db->prepare(
            "SELECT f.*, (SELECT COUNT(*) FROM feedback_attachments a WHERE a.feedback_id = f.id) AS attachments
             FROM feedback f $where ORDER BY f.created_at DESC, f.id DESC LIMIT " . max(1, $limit)
        );
        $stmt->execute($args);

        return $stmt->fetchAll();
    }

    /** @param array{product?:string, status?:string, unread?:bool, q?:string} $filter */
    public function count(array $filter = []): int
    {
        [$where, $args] = $this->where($filter);
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM feedback f $where");
        $stmt->execute($args);

        return (int) $stmt->fetchColumn();
    }

    /** @return list<string> */
    public function products(): array
    {
        return $this->db->query('SELECT DISTINCT product FROM feedback ORDER BY product COLLATE NOCASE')->fetchAll(PDO::FETCH_COLUMN);
    }

    public function unreadCount(): int
    {
        return (int) $this->db->query('SELECT COUNT(*) FROM feedback WHERE read_at IS NULL')->fetchColumn();
    }

    public function markRead(int $id, ?int $now = null): void
    {
        $this->db->prepare('UPDATE feedback SET read_at = ? WHERE id = ? AND read_at IS NULL')->execute([$now ?? time(), $id]);
        $this->reminderDue();
    }

    public function markUnread(int $id): void
    {
        $this->db->prepare('UPDATE feedback SET read_at = NULL WHERE id = ?')->execute([$id]);
    }

    public function markAllRead(?int $now = null): void
    {
        $this->db->prepare('UPDATE feedback SET read_at = ? WHERE read_at IS NULL')->execute([$now ?? time()]);
        $this->reminderDue();
    }

    public function update(int $id, string $status, string $notes): void
    {
        if (!in_array($status, self::STATUSES, true)) {
            $status = 'new';
        }
        $this->db->prepare('UPDATE feedback SET status = ?, notes = ? WHERE id = ?')
            ->execute([$status, mb_substr($notes, 0, 5000), $id]);
    }

    /**
     * Stored file names of the attachments, then the feedback row (and, by
     * cascade, its attachment rows). The caller deletes the files.
     *
     * @return list<string> stored file names
     */
    public function delete(int $id): array
    {
        $names = array_column($this->attachments($id), 'stored_name');
        $this->db->prepare('DELETE FROM feedback WHERE id = ?')->execute([$id]);
        $this->reminderDue();

        return $names;
    }

    /**
     * True exactly once per batch: when the unread count has reached the
     * threshold and no reminder is outstanding. The flag is cleared again
     * once the unread count drops below the threshold, so the next batch of
     * five sends a new reminder. Call after anything that changes the count.
     */
    public function reminderDue(): bool
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $unread = $this->unreadCount();
            $sent = (string) ($this->db->query("SELECT value FROM feedback_meta WHERE key = 'reminder_sent'")->fetchColumn() ?: '0') === '1';

            $due = false;
            if ($unread >= self::REMINDER_THRESHOLD && !$sent) {
                $due = true;
                $this->setSent(true);
            } elseif ($unread < self::REMINDER_THRESHOLD && $sent) {
                $this->setSent(false);
            }
            $this->db->exec('COMMIT');

            return $due;
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    /**
     * Deletes the attachments of feedback received before $cutoff.
     *
     * @return list<string> stored file names, for the caller to unlink
     */
    public function purgeAttachments(int $cutoff): array
    {
        $stmt = $this->db->prepare(
            'SELECT a.id, a.stored_name FROM feedback_attachments a JOIN feedback f ON f.id = a.feedback_id WHERE f.created_at < ?'
        );
        $stmt->execute([$cutoff]);
        $rows = $stmt->fetchAll();
        $delete = $this->db->prepare('DELETE FROM feedback_attachments WHERE id = ?');
        foreach ($rows as $row) {
            $delete->execute([$row['id']]);
        }

        return array_column($rows, 'stored_name');
    }

    public function meta(string $key): string
    {
        $stmt = $this->db->prepare('SELECT value FROM feedback_meta WHERE key = ?');
        $stmt->execute([$key]);

        return (string) ($stmt->fetchColumn() ?: '');
    }

    public function setMeta(string $key, string $value): void
    {
        $this->db->prepare('INSERT INTO feedback_meta (key, value) VALUES (?, ?)
            ON CONFLICT(key) DO UPDATE SET value = excluded.value')->execute([$key, $value]);
    }

    /** Un-flag after a failed send so the next submission tries again. */
    public function reminderFailed(): void
    {
        $this->setSent(false);
    }

    private function setSent(bool $sent): void
    {
        $this->db->prepare("INSERT INTO feedback_meta (key, value) VALUES ('reminder_sent', ?)
            ON CONFLICT(key) DO UPDATE SET value = excluded.value")->execute([$sent ? '1' : '0']);
    }

    /** @return array{0:string, 1:list<mixed>} */
    private function where(array $filter): array
    {
        $parts = [];
        $args = [];
        if (($filter['product'] ?? '') !== '') {
            $parts[] = 'f.product = ?';
            $args[] = $filter['product'];
        }
        if (in_array($filter['status'] ?? '', self::STATUSES, true)) {
            $parts[] = 'f.status = ?';
            $args[] = $filter['status'];
        }
        if (!empty($filter['unread'])) {
            $parts[] = 'f.read_at IS NULL';
        }
        if (($filter['q'] ?? '') !== '') {
            $like = '%' . addcslashes($filter['q'], '%_\\') . '%';
            $parts[] = "(f.message LIKE ? ESCAPE '\\' OR f.summary LIKE ? ESCAPE '\\' OR f.product LIKE ? ESCAPE '\\')";
            array_push($args, $like, $like, $like);
        }

        return [$parts === [] ? '' : 'WHERE ' . implode(' AND ', $parts), $args];
    }
}
