<?php

declare(strict_types=1);

namespace Modules\Feedback;

use PDO;

/**
 * API keys for the apps that send feedback. A key is 32 random bytes, so a
 * fast SHA-256 is enough to store it (there is nothing to brute-force); the
 * plain key exists only in the admin page that creates it. Keys are bound to
 * one product and can be revoked.
 *
 * A key shipped inside an app can be extracted by someone determined, so it
 * is an identifier and an off switch, not a secret: revoke and replace it
 * if it leaks.
 */
final class Keys
{
    public const PREFIX = 'bvfk_';

    public function __construct(private readonly PDO $db)
    {
    }

    /** @return array{id:int, key:string} the plain key, to show once */
    public function create(string $label, string $product, ?int $now = null): array
    {
        $key = self::PREFIX . bin2hex(random_bytes(32));
        $this->db->prepare(
            'INSERT INTO feedback_keys (label, product, key_hash, key_hint, created_at) VALUES (?, ?, ?, ?, ?)'
        )->execute([mb_substr($label, 0, 100), $product, self::hash($key), substr($key, -4), $now ?? time()]);

        return ['id' => (int) $this->db->lastInsertId(), 'key' => $key];
    }

    /** @return array<string, mixed>|null the active key's row, or null if unknown or revoked */
    public function authenticate(string $key, ?int $now = null): ?array
    {
        if (!str_starts_with($key, self::PREFIX) || strlen($key) > 100) {
            return null;
        }
        $stmt = $this->db->prepare('SELECT * FROM feedback_keys WHERE key_hash = ? AND revoked_at IS NULL');
        $stmt->execute([self::hash($key)]);
        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }
        $this->db->prepare('UPDATE feedback_keys SET last_used_at = ? WHERE id = ?')->execute([$now ?? time(), $row['id']]);

        return $row;
    }

    public function revoke(int $id, ?int $now = null): void
    {
        $this->db->prepare('UPDATE feedback_keys SET revoked_at = ? WHERE id = ? AND revoked_at IS NULL')->execute([$now ?? time(), $id]);
    }

    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        return $this->db->query('SELECT * FROM feedback_keys ORDER BY revoked_at IS NOT NULL, id DESC')->fetchAll();
    }

    public function find(int $id): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM feedback_keys WHERE id = ?');
        $stmt->execute([$id]);

        return $stmt->fetch() ?: null;
    }

    private static function hash(string $key): string
    {
        return hash('sha256', $key);
    }
}
