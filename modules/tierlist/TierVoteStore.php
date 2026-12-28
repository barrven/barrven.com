<?php

declare(strict_types=1);

namespace Modules\Tierlist;

use Core\Db;
use Core\HttpException;
use PDO;

/**
 * Data access for group votes: rooms where everyone votes on the tier of the
 * same item at the same time. The rooms, voters and codes are ShowdownStore's
 * (kind 'tiers'); this class holds what is different: the item the room is on,
 * votes per item, and a result that is written back to the list's tiers.
 *
 * When everyone in the room has answered, the item locks and the room moves to
 * the next open one. Only the host can reopen it. Someone whose page hasn't
 * checked in for PRESENT_SECONDS isn't waited for; their votes still count.
 *
 * An item goes to the tier with the most votes. A tie goes to the tied tier
 * nearest the group's average, then to the higher one. Skips don't count.
 */
final class TierVoteStore
{
    public const KIND = 'tiers';

    /** People in one room. Joining is free, so something has to stop a script filling it. */
    public const MAX_VOTERS = 100;

    /** Pages poll every 1.5 seconds while visible, so this long without a word means they left. */
    public const PRESENT_SECONDS = 12;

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
    public function addVoter(int $roomId, string $name, int $now): int
    {
        $insert = $this->db->prepare(
            "INSERT INTO showdown_voters (showdown_id, voter_name, last_seen)
             SELECT :id, :name, :now WHERE EXISTS (SELECT 1 FROM showdowns WHERE showdown_id = :id AND status = 'open' AND kind = 'tiers')
               AND (SELECT COUNT(*) FROM showdown_voters WHERE showdown_id = :id) < :max"
        );
        $insert->bindValue(':id', $roomId, PDO::PARAM_INT);
        $insert->bindValue(':name', $name);
        $insert->bindValue(':now', $now, PDO::PARAM_INT);
        $insert->bindValue(':max', self::MAX_VOTERS, PDO::PARAM_INT);
        $insert->execute();
        if ($insert->rowCount() !== 1) {
            throw new HttpException(409, 'That room is full or has just ended.');
        }

        return (int) $this->db->lastInsertId();
    }

    /** Notes that a voter's page is still open. Written at most every few seconds, since pages poll constantly. */
    public function seen(int $voterId, int $now): void
    {
        $stmt = $this->db->prepare('UPDATE showdown_voters SET last_seen = :now WHERE voter_id = :voter AND last_seen <= :now - 3');
        $stmt->bindValue(':now', $now, PDO::PARAM_INT);
        $stmt->bindValue(':voter', $voterId, PDO::PARAM_INT);
        $stmt->execute();
    }

    /** Records (or changes) a vote on the item the room is on; a null tier is a skip. Refused once that item is locked. */
    public function vote(int $roomId, int $voterId, string $fileName, ?string $tier): void
    {
        if ($tier !== null && !in_array($tier, Store::TIERS, true)) {
            throw new HttpException(400, 'Unknown tier');
        }

        // One statement, so a vote can't slip in after the item is locked or the vote finished
        $stmt = $this->db->prepare(
            "INSERT INTO tier_votes (voter_id, file_name, tier)
             SELECT v.voter_id, i.file_name, :tier
             FROM showdowns s
             JOIN showdown_voters v ON v.showdown_id = s.showdown_id
             JOIN showdown_items i ON i.showdown_id = s.showdown_id AND i.position = s.current_position AND i.locked = 0
             WHERE s.showdown_id = :id AND s.kind = 'tiers' AND s.status = 'open' AND s.voting_started = 1
               AND v.voter_id = :voter AND i.file_name = :file
             ON CONFLICT (voter_id, file_name) DO UPDATE SET tier = excluded.tier"
        );
        $stmt->bindValue(':tier', $tier, $tier === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':id', $roomId, PDO::PARAM_INT);
        $stmt->bindValue(':voter', $voterId, PDO::PARAM_INT);
        $stmt->bindValue(':file', $fileName);
        $stmt->execute();
        if ($stmt->rowCount() !== 1) {
            throw new HttpException(409, 'Voting on that one has closed.');
        }
    }

    /**
     * Locks the current item and moves the room on, if everyone in the room has answered it.
     * Called on every vote and poll, because someone leaving can complete an item too.
     */
    public function settle(int $roomId, int $now): void
    {
        $complete =
            "locked = 0 AND showdown_id = :id
             AND position = (SELECT current_position FROM showdowns WHERE showdown_id = :id AND status = 'open' AND voting_started = 1)
             AND EXISTS (SELECT 1 FROM showdown_voters v WHERE v.showdown_id = :id AND v.last_seen >= :since)
             AND NOT EXISTS (
                 SELECT 1 FROM showdown_voters v WHERE v.showdown_id = :id AND v.last_seen >= :since
                 AND NOT EXISTS (SELECT 1 FROM tier_votes t WHERE t.voter_id = v.voter_id AND t.file_name = showdown_items.file_name))";
        $params = [':id' => $roomId, ':since' => $now - self::PRESENT_SECONDS];

        // Read first: nearly every poll finds nothing to do, and shouldn't take the write lock
        $ready = $this->run("SELECT position FROM showdown_items WHERE $complete", $params)->fetchColumn();
        if ($ready === false) {
            return;
        }

        $this->db->beginTransaction();
        try {
            if ($this->run("UPDATE showdown_items SET locked = 1 WHERE $complete AND position = :pos", $params + [':pos' => (int) $ready])->rowCount() === 1) {
                $this->advance($roomId, (int) $ready);
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    // ---- Host controls ----

    /** Puts an item on everyone's screen. */
    public function goTo(int $roomId, int $position): void
    {
        $this->run(
            "UPDATE showdowns SET current_position = :pos WHERE showdown_id = :id AND status = 'open'
             AND EXISTS (SELECT 1 FROM showdown_items WHERE showdown_id = :id AND position = :pos)",
            [':id' => $roomId, ':pos' => $position]
        );
    }

    /** Closes voting on an item without waiting for the rest of the room, and moves on. */
    public function lock(int $roomId, int $position): void
    {
        $this->db->beginTransaction();
        try {
            // Nothing to do if the last vote came in first and it is already locked
            if ($this->run('UPDATE showdown_items SET locked = 1 WHERE showdown_id = :id AND position = :pos AND locked = 0',
                [':id' => $roomId, ':pos' => $position])->rowCount() === 1) {
                $this->advance($roomId, $position);
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * Opens voting on a locked item again and shows it. Its votes are cleared, so everyone
     * votes afresh: with the old ones kept, it would count as complete and lock at once.
     */
    public function reopen(int $roomId, int $position): void
    {
        $params = [':id' => $roomId, ':pos' => $position];
        $this->db->beginTransaction();
        try {
            if ($this->run('UPDATE showdown_items SET locked = 0 WHERE showdown_id = :id AND position = :pos AND locked = 1', $params)->rowCount() === 1) {
                $this->run(
                    'DELETE FROM tier_votes WHERE voter_id IN (SELECT voter_id FROM showdown_voters WHERE showdown_id = :id)
                     AND file_name = (SELECT file_name FROM showdown_items WHERE showdown_id = :id AND position = :pos)', $params);
                $this->goTo($roomId, $position);
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** From an item just locked to the next open one, wrapping round; stays put when all are locked. */
    private function advance(int $roomId, int $from): void
    {
        $this->run(
            'UPDATE showdowns SET current_position = COALESCE(
                 (SELECT MIN(position) FROM showdown_items WHERE showdown_id = :id AND locked = 0 AND position > :from),
                 (SELECT MIN(position) FROM showdown_items WHERE showdown_id = :id AND locked = 0),
                 current_position)
             WHERE showdown_id = :id AND current_position = :from',
            [':id' => $roomId, ':from' => $from]
        );
    }

    // ---- State ----

    /**
     * Everything the pages show, as they poll it. The votes on an item are only included once
     * it is locked, so nobody (the host included) is swayed by them.
     *
     * @param int|null $voterId whose own answer to include
     */
    public function state(int $roomId, ?int $voterId, int $now): array
    {
        $room = $this->run('SELECT status, voting_started, current_position FROM showdowns WHERE showdown_id = :id', [':id' => $roomId])->fetch();
        $items = $this->run('SELECT file_name, position, locked FROM showdown_items WHERE showdown_id = :id ORDER BY position', [':id' => $roomId])->fetchAll();
        $tallies = $this->tallies($roomId);

        $current = null;
        $outcomes = [];
        foreach ($items as $item) {
            $votes = $tallies[$item['file_name']] ?? [];
            // null = still open, '' = locked without a vote
            $outcomes[] = (int) $item['locked'] !== 1 ? null : ($votes === [] ? '' : self::winner($votes));
            if ((int) $item['position'] === (int) $room['current_position']) {
                $current = ['name' => $item['file_name'], 'position' => (int) $item['position'], 'locked' => (int) $item['locked'] === 1,
                    'tier' => end($outcomes), 'votes' => (int) $item['locked'] === 1 ? (object) $votes : null];
            }
        }

        $stmt = $this->db->prepare(
            'SELECT v.voter_id, v.voter_name, v.last_seen >= :since AS present, t.voter_id IS NOT NULL AS voted, t.tier FROM showdown_voters v
             LEFT JOIN tier_votes t ON t.voter_id = v.voter_id AND t.file_name = :file WHERE v.showdown_id = :id ORDER BY v.voter_id'
        );
        $stmt->bindValue(':since', $now - self::PRESENT_SECONDS, PDO::PARAM_INT);
        $stmt->bindValue(':file', $current['name'] ?? '');
        $stmt->bindValue(':id', $roomId, PDO::PARAM_INT);
        $stmt->execute();

        $voters = [];
        $mine = null;
        $waiting = 0;
        foreach ($stmt->fetchAll() as $row) {
            $present = (bool) $row['present'];
            $voted = (bool) $row['voted'];
            $voters[] = ['name' => $row['voter_name'], 'present' => $present, 'voted' => $voted];
            $waiting += $present && !$voted ? 1 : 0;
            if ((int) $row['voter_id'] === $voterId) {
                $mine = ['voted' => $voted, 'tier' => $row['tier']];
            }
        }

        return [
            'status' => $room['status'],
            'started' => (int) $room['voting_started'] === 1,
            'item' => $current,
            'outcomes' => $outcomes,
            'has_votes' => $tallies !== [],
            'voters' => $voters,
            'waiting' => $waiting,
            'mine' => $mine,
        ];
    }

    /** How many people answered at least one item. */
    public function voterCount(int $roomId): int
    {
        return (int) $this->run(
            'SELECT COUNT(DISTINCT t.voter_id) FROM tier_votes t JOIN showdown_voters v ON v.voter_id = t.voter_id WHERE v.showdown_id = :id',
            [':id' => $roomId]
        )->fetchColumn();
    }

    // ---- Finishing ----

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

    /** Runs a statement whose parameters are all integers. @param array<string, int> $params */
    private function run(string $sql, array $params): \PDOStatement
    {
        $stmt = $this->db->prepare($sql);
        foreach ($params as $name => $value) {
            $stmt->bindValue($name, $value, PDO::PARAM_INT);
        }
        $stmt->execute();

        return $stmt;
    }
}
