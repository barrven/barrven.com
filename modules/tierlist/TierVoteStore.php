<?php

declare(strict_types=1);

namespace Modules\Tierlist;

use Core\Db;
use Core\HttpException;
use PDO;

/**
 * Data access for group votes: rooms where everyone votes on the tier of each
 * item. The rooms, voters and codes are ShowdownStore's (kind 'tiers'); this
 * class holds what is different: no lobby, votes per item, and a result that
 * is written back to the list's tiers.
 *
 * An item goes to the tier with the most votes. A tie goes to the tied tier
 * nearest the group's average, then to the higher one. Skips don't count.
 */
final class TierVoteStore
{
    public const KIND = 'tiers';

    /** People in one room. Joining is free, so something has to stop a script filling it. */
    public const MAX_VOTERS = 100;

    private PDO $db;
    private ShowdownStore $rooms;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Db::module('tierlist');
        $this->rooms = new ShowdownStore($this->db);
    }

    /** Opens a vote on the list's unranked items, or on all of them (or returns the one already open). */
    public function start(int $listId, bool $unrankedOnly): array
    {
        $stmt = $this->db->prepare(
            'SELECT file_name FROM list_files WHERE list_id = ?' . ($unrankedOnly ? ' AND file_tier IS NULL' : '') . ' ORDER BY file_id'
        );
        $stmt->execute([$listId]);

        return $this->rooms->open($listId, self::KIND, $stmt->fetchAll(PDO::FETCH_COLUMN), 1,
            $unrankedOnly ? 'Every item already has a tier. Choose all items to vote on them again.' : 'Add some files to the list first.');
    }

    /** Joins the room, at any time while it is open. */
    public function addVoter(int $roomId, string $name): int
    {
        $insert = $this->db->prepare(
            "INSERT INTO showdown_voters (showdown_id, voter_name)
             SELECT :id, :name WHERE EXISTS (SELECT 1 FROM showdowns WHERE showdown_id = :id AND status = 'open' AND kind = 'tiers')
               AND (SELECT COUNT(*) FROM showdown_voters WHERE showdown_id = :id) < :max"
        );
        $insert->bindValue(':id', $roomId, PDO::PARAM_INT);
        $insert->bindValue(':name', $name);
        $insert->bindValue(':max', self::MAX_VOTERS, PDO::PARAM_INT);
        $insert->execute();
        if ($insert->rowCount() !== 1) {
            throw new HttpException(409, 'That room is full or has just ended.');
        }

        return (int) $this->db->lastInsertId();
    }

    /** Records (or changes) one voter's vote on one item; a null tier is a skip. */
    public function vote(int $roomId, int $voterId, string $fileName, ?string $tier): void
    {
        if ($tier !== null && !in_array($tier, Store::TIERS, true)) {
            throw new HttpException(400, 'Unknown tier');
        }

        // One statement, so a vote can't slip in after finish() has counted
        $stmt = $this->db->prepare(
            "INSERT INTO tier_votes (voter_id, file_name, tier)
             SELECT v.voter_id, i.file_name, :tier
             FROM showdowns s
             JOIN showdown_voters v ON v.showdown_id = s.showdown_id
             JOIN showdown_items i ON i.showdown_id = s.showdown_id
             WHERE s.showdown_id = :id AND s.kind = 'tiers' AND s.status = 'open' AND v.voter_id = :voter AND i.file_name = :file
             ON CONFLICT (voter_id, file_name) DO UPDATE SET tier = excluded.tier"
        );
        $stmt->bindValue(':tier', $tier, $tier === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':id', $roomId, PDO::PARAM_INT);
        $stmt->bindValue(':voter', $voterId, PDO::PARAM_INT);
        $stmt->bindValue(':file', $fileName);
        $stmt->execute();
        if ($stmt->rowCount() !== 1) {
            throw new HttpException(409, 'This vote has ended.');
        }
    }

    /** One voter's answers so far. @return array<string, ?string> file name => tier, null for a skip */
    public function votesBy(int $voterId): array
    {
        $stmt = $this->db->prepare('SELECT file_name, tier FROM tier_votes WHERE voter_id = ?');
        $stmt->execute([$voterId]);

        return $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    /** @return array{total: int, voted: int, voters: list<array{name: string, answered: int}>} voted = items with at least one vote */
    public function progress(int $roomId): array
    {
        $voters = $this->db->prepare(
            'SELECT v.voter_name, COUNT(t.file_name) AS answered FROM showdown_voters v
             LEFT JOIN tier_votes t ON t.voter_id = v.voter_id WHERE v.showdown_id = ? GROUP BY v.voter_id ORDER BY v.voter_id'
        );
        $voters->execute([$roomId]);

        return [
            'total' => count($this->rooms->itemNames($roomId)),
            'voted' => count($this->tallies($roomId)),
            'voters' => array_map(
                static fn (array $r): array => ['name' => $r['voter_name'], 'answered' => (int) $r['answered']],
                $voters->fetchAll()
            ),
        ];
    }

    /**
     * Ends the vote and moves every item that got a vote to its winning tier. Items nobody
     * voted on stay where they were. Returns false if there are no votes, or it isn't open.
     */
    public function finish(int $roomId): bool
    {
        $this->db->beginTransaction();
        try {
            // First, so the write lock is held before anything is counted
            $flip = $this->db->prepare("UPDATE showdowns SET status = 'closed' WHERE showdown_id = ? AND status = 'open' AND kind = 'tiers'");
            $flip->execute([$roomId]);
            $tallies = $this->tallies($roomId);
            if ($flip->rowCount() !== 1 || $tallies === []) {
                $this->db->rollBack();
                return false;
            }

            $item = $this->db->prepare('UPDATE showdown_items SET final_tier = ? WHERE showdown_id = ? AND file_name = ?');
            $file = $this->db->prepare(
                'UPDATE list_files SET file_tier = ? WHERE file_name = ? AND list_id = (SELECT list_id FROM showdowns WHERE showdown_id = ?)'
            );
            foreach ($tallies as $name => $counts) {
                $tier = self::winner($counts);
                $item->execute([$tier, $roomId, $name]);
                $file->execute([$tier, $name, $roomId]);
            }

            // Only the latest result is kept per list
            $this->db->prepare(
                "DELETE FROM showdowns WHERE status = 'closed' AND kind = 'tiers' AND showdown_id <> ?
                 AND list_id = (SELECT list_id FROM showdowns WHERE showdown_id = ?)"
            )->execute([$roomId, $roomId]);
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }

        return true;
    }

    /** @param array<string, int> $counts votes per tier letter, at least one of them above zero */
    public static function winner(array $counts): string
    {
        $most = max($counts);
        $sum = 0;
        foreach (Store::TIERS as $i => $tier) {
            $sum += $i * ($counts[$tier] ?? 0);
        }
        $average = $sum / array_sum($counts);

        $winner = null;
        $nearest = INF;
        foreach (Store::TIERS as $i => $tier) {   // best tier first, so an exact tie goes to the higher one
            if (($counts[$tier] ?? 0) === $most && abs($i - $average) < $nearest - 1e-9) {
                $winner = $tier;
                $nearest = abs($i - $average);
            }
        }

        return (string) $winner;
    }

    /**
     * A finished vote by tier, best first, with how the group voted on each item. '' holds the
     * items nobody voted on. Files since deleted from the list are left out.
     *
     * @return array<string, list<array{file_name: string, votes: array<string, int>}>>
     */
    public function results(int $roomId): array
    {
        $stmt = $this->db->prepare(
            "SELECT i.file_name, i.final_tier FROM showdown_items i
             JOIN showdowns s ON s.showdown_id = i.showdown_id
             JOIN list_files f ON f.list_id = s.list_id AND f.file_name = i.file_name
             WHERE i.showdown_id = ? AND s.status = 'closed' ORDER BY i.position"
        );
        $stmt->execute([$roomId]);

        $tallies = $this->tallies($roomId);
        $tiers = array_fill_keys([...Store::TIERS, ''], []);
        foreach ($stmt->fetchAll() as $row) {
            $tiers[(string) $row['final_tier']][] = ['file_name' => $row['file_name'], 'votes' => $tallies[$row['file_name']] ?? []];
        }

        return $tiers;
    }

    /** Room code of the list's latest finished vote, or null. */
    public function latestCodeForList(int $listId): ?string
    {
        $stmt = $this->db->prepare(
            "SELECT room_code FROM showdowns WHERE list_id = ? AND kind = 'tiers' AND status = 'closed' ORDER BY showdown_id DESC LIMIT 1"
        );
        $stmt->execute([$listId]);
        $code = $stmt->fetchColumn();

        return $code === false ? null : (string) $code;
    }

    /** Votes per item and tier, best tier first; items with none (or only skips) are missing. @return array<string, array<string, int>> */
    private function tallies(int $roomId): array
    {
        $stmt = $this->db->prepare(
            'SELECT t.file_name, t.tier, COUNT(*) AS votes FROM tier_votes t
             JOIN showdown_voters v ON v.voter_id = t.voter_id
             WHERE v.showdown_id = ? AND t.tier IS NOT NULL GROUP BY t.file_name, t.tier'
        );
        $stmt->execute([$roomId]);

        $tallies = [];
        foreach ($stmt->fetchAll() as $row) {
            $tallies[$row['file_name']][$row['tier']] = (int) $row['votes'];
        }

        return array_map(
            static fn (array $counts): array => array_intersect_key(array_replace(array_fill_keys(Store::TIERS, 0), $counts), $counts),
            $tallies
        );
    }
}
