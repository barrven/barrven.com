<?php

declare(strict_types=1);

namespace Modules\Randomizer;

use Core\HttpException;
use PDO;

/**
 * A signed-in account's saved Scale Randomizer state: a JSON object of named strings, one row per account.
 * Only the names in KEYS are accepted, each value is a string of at most MAX_VALUE characters (null removes it),
 * so an account can't store anything else here.
 */
final class StateStore
{
    /** The names the page saves (they are also its localStorage keys). */
    public const KEYS = [
        'scale-randomizer-progress',
        'scale-randomizer-problems',
        'scale-randomizer-clef',
        'scale-randomizer-tab',
        'scale-randomizer-builder',
        'scale-randomizer-builder-set',
        'scale-randomizer-presets',
        'scale-randomizer-tempo',
        'scale-randomizer-player-options',
        'scale-randomizer-etude-variation',
        'scale-randomizer-sheet-zoom',
    ];

    public const MAX_VALUE = 30000;
    public const MAX_CHANGES = 20;

    public function __construct(private readonly PDO $db)
    {
    }

    /** Removes the account's saved state (account deletion). */
    public function deleteFor(int $userId): void
    {
        $stmt = $this->db->prepare('DELETE FROM states WHERE user_id = :id');
        $stmt->bindValue(':id', $userId, PDO::PARAM_INT);
        $stmt->execute();
    }

    /** @return array<string, string> */
    public function load(int $userId): array
    {
        $stmt = $this->db->prepare('SELECT data FROM states WHERE user_id = :id');
        $stmt->bindValue(':id', $userId, PDO::PARAM_INT);
        $stmt->execute();
        $data = json_decode((string) ($stmt->fetchColumn() ?: '{}'), true);

        return is_array($data) ? array_filter($data, 'is_string') : [];
    }

    /**
     * Merge $changes (name => string, or null to remove) into the account's state and return the result.
     *
     * @param array<mixed> $changes
     * @return array<string, string>
     */
    public function apply(int $userId, array $changes): array
    {
        if ($changes === [] || count($changes) > self::MAX_CHANGES) {
            throw new HttpException(422, 'Nothing to save, or too many changes at once.');
        }
        foreach ($changes as $name => $value) {
            if (!in_array($name, self::KEYS, true) || ($value !== null && (!is_string($value) || strlen($value) > self::MAX_VALUE))) {
                throw new HttpException(422, 'That setting cannot be saved.');
            }
        }

        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $state = $this->load($userId);
            foreach ($changes as $name => $value) {
                if ($value === null) {
                    unset($state[$name]);
                } else {
                    $state[$name] = $value;
                }
            }
            $stmt = $this->db->prepare(
                'INSERT INTO states (user_id, data, updated_at) VALUES (:id, :data, :now)
                 ON CONFLICT(user_id) DO UPDATE SET data = excluded.data, updated_at = excluded.updated_at'
            );
            $stmt->bindValue(':id', $userId, PDO::PARAM_INT);
            $stmt->bindValue(':data', json_encode($state, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            $stmt->bindValue(':now', time(), PDO::PARAM_INT);
            $stmt->execute();
            $this->db->exec('COMMIT');
        } catch (\Throwable $error) {
            $this->db->exec('ROLLBACK');
            throw $error;
        }

        return $state;
    }
}
