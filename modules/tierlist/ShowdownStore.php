<?php

declare(strict_types=1);

namespace Modules\Tierlist;

use Core\Db;
use Core\HttpException;
use PDO;

/**
 * Data access for Final Showdown rooms. Scoring is a Borda count: with N
 * items, a voter's 1st choice earns N points, 2nd earns N-1, ... last earns 1.
 * Ties go to whichever item got more 1st-place votes, then to its original
 * order in the S tier.
 */
final class ShowdownStore
{
    private const CODES = 10000;   // four digits, 0000 to 9999
    public const MIN_ITEMS = 2;

    /** showdowns.kind: a Final Showdown, as opposed to a group vote (TierVoteStore::KIND), which uses the same rooms. */
    public const KIND = 'final';

    /** Failed joins allowed per client in any rolling hour. This, not the short code, is what makes guessing impractical. */
    public const JOIN_ATTEMPTS_PER_HOUR = 20;
    public const JOIN_WINDOW = 3600;

    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Db::module('tierlist');
    }

    // ---- Join throttle ----

    /**
     * Spends one join attempt for $client (an IP address), counted and recorded in one write
     * transaction so parallel requests can't all slip under the limit. Returns the attempt's id,
     * to pass to refundJoin() when the join succeeds, or null when the client is over the limit.
     */
    public function reserveJoin(string $client, int $now): ?int
    {
        $id = self::client($client);

        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $purge = $this->db->prepare('DELETE FROM showdown_join_attempts WHERE created_at <= ?');
            $purge->bindValue(1, $now - self::JOIN_WINDOW, PDO::PARAM_INT);
            $purge->execute();

            $count = $this->db->prepare('SELECT COUNT(*) FROM showdown_join_attempts WHERE client = ?');
            $count->execute([$id]);
            if ((int) $count->fetchColumn() >= self::JOIN_ATTEMPTS_PER_HOUR) {
                $this->db->exec('COMMIT');
                return null;
            }

            $insert = $this->db->prepare('INSERT INTO showdown_join_attempts (client, created_at) VALUES (?, ?)');
            $insert->bindValue(1, $id);
            $insert->bindValue(2, $now, PDO::PARAM_INT);
            $insert->execute();
            $attempt = (int) $this->db->lastInsertId();
            $this->db->exec('COMMIT');

            return $attempt;
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    /** A join that worked doesn't count against the limit. */
    public function refundJoin(int $attemptId): void
    {
        $stmt = $this->db->prepare('DELETE FROM showdown_join_attempts WHERE attempt_id = ?');
        $stmt->bindValue(1, $attemptId, PDO::PARAM_INT);
        $stmt->execute();
    }

    // ---- Rooms ----

    /** A room of either kind. @return array{showdown_id: int, list_id: int, room_code: string, kind: string, status: string, voting_started: int, user_id: int, list_name: string}|null */
    public function byCode(string $code): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT s.showdown_id, s.list_id, s.room_code, s.kind, s.status, s.voting_started, l.user_id, l.list_name
             FROM showdowns s JOIN lists l ON l.list_id = s.list_id WHERE s.room_code = ?'
        );
        $stmt->execute([$code]);

        return $stmt->fetch() ?: null;
    }

    /** The list's open room of this kind, if any. */
    public function openForList(int $listId, string $kind = self::KIND): ?array
    {
        $stmt = $this->db->prepare("SELECT showdown_id, room_code, voting_started FROM showdowns WHERE list_id = ? AND kind = ? AND status = 'open'");
        $stmt->execute([$listId, $kind]);

        return $stmt->fetch() ?: null;
    }

    /** Opens a showdown over the list's current S tier (or returns the one already open). */
    public function start(int $listId): array
    {
        $stmt = $this->db->prepare("SELECT file_name FROM list_files WHERE list_id = ? AND file_tier = 'S' ORDER BY file_id");
        $stmt->execute([$listId]);

        return $this->open($listId, self::KIND, $stmt->fetchAll(PDO::FETCH_COLUMN), self::MIN_ITEMS,
            'Put at least ' . self::MIN_ITEMS . ' items in the S tier to start a Final Showdown.');
    }

    /**
     * Opens a room of the given kind over $files, or returns the list's open one of that kind.
     * A list has one open room at a time (one_open_showdown_per_list), so a room of the other
     * kind is a 409.
     *
     * @param list<string> $files
     */
    public function open(int $listId, string $kind, array $files, int $minItems, string $tooFew): array
    {
        $existing = $this->existingRoom($listId, $kind);
        if ($existing !== null) {
            return $existing;
        }
        if (count($files) < $minItems) {
            throw new HttpException(400, $tooFew);
        }

        $this->db->beginTransaction();
        try {
            $code = $this->newCode();
            $this->db->prepare('INSERT INTO showdowns (list_id, room_code, kind) VALUES (?, ?, ?)')->execute([$listId, $code, $kind]);
            $id = (int) $this->db->lastInsertId();

            $insert = $this->db->prepare('INSERT INTO showdown_items (showdown_id, file_name, position) VALUES (?, ?, ?)');
            foreach ($files as $i => $file) {
                $insert->execute([$id, $file, $i + 1]);
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            // Lost a race with another tab starting one: use theirs
            return $this->existingRoom($listId, $kind) ?? throw $e;
        }

        return ['showdown_id' => $id, 'room_code' => $code];
    }

    /** The list's open room of this kind, null if it has none, a 409 if the other kind is open. */
    private function existingRoom(int $listId, string $kind): ?array
    {
        $open = $this->openForList($listId, $kind);
        if ($open === null && $this->openForList($listId, $kind === self::KIND ? TierVoteStore::KIND : self::KIND) !== null) {
            throw new HttpException(409, ($kind === self::KIND ? 'A group vote' : 'A Final Showdown') . ' is already in progress for this list.');
        }

        return $open;
    }

    public function cancel(int $showdownId): void
    {
        $this->db->prepare("DELETE FROM showdowns WHERE showdown_id = ? AND status = 'open'")->execute([$showdownId]);
    }

    /** @return list<string> file names in their original order */
    public function itemNames(int $showdownId): array
    {
        $stmt = $this->db->prepare('SELECT file_name FROM showdown_items WHERE showdown_id = ? ORDER BY position');
        $stmt->execute([$showdownId]);

        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    // ---- Voters ----

    /** Adds a voter while the lobby is open; a 409 once voting has started (or the showdown ended). */
    public function addVoter(int $showdownId, string $name): int
    {
        $insert = $this->db->prepare(
            "INSERT INTO showdown_voters (showdown_id, voter_name)
             SELECT ?, ? WHERE EXISTS (SELECT 1 FROM showdowns WHERE showdown_id = ? AND status = 'open' AND voting_started = 0)"
        );
        $insert->execute([$showdownId, $name, $showdownId]);
        if ($insert->rowCount() !== 1) {
            throw new HttpException(409, 'Voting has already started, so no one else can join.');
        }

        return (int) $this->db->lastInsertId();
    }

    /**
     * Locks the lobby and opens voting. Returns false if it was already
     * started, ended, or has no voters yet.
     */
    public function startVoting(int $showdownId): bool
    {
        $stmt = $this->db->prepare(
            "UPDATE showdowns SET voting_started = 1
             WHERE showdown_id = ? AND status = 'open' AND voting_started = 0
               AND EXISTS (SELECT 1 FROM showdown_voters WHERE showdown_id = ?)"
        );
        $stmt->execute([$showdownId, $showdownId]);

        return $stmt->rowCount() === 1;
    }

    /** @return array{voter_id: int, voter_name: string, submitted: bool}|null */
    public function voter(int $showdownId, int $voterId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT voter_id, voter_name, submitted_at IS NOT NULL AS submitted FROM showdown_voters WHERE showdown_id = ? AND voter_id = ?'
        );
        $stmt->execute([$showdownId, $voterId]);
        $row = $stmt->fetch();

        return $row ? ['voter_id' => (int) $row['voter_id'], 'voter_name' => $row['voter_name'], 'submitted' => (bool) $row['submitted']] : null;
    }

    /** @return list<array{name: string, submitted: bool}> */
    public function voters(int $showdownId): array
    {
        $stmt = $this->db->prepare(
            'SELECT voter_name, submitted_at IS NOT NULL AS submitted FROM showdown_voters WHERE showdown_id = ? ORDER BY voter_id'
        );
        $stmt->execute([$showdownId]);

        return array_map(
            static fn (array $r): array => ['name' => $r['voter_name'], 'submitted' => (bool) $r['submitted']],
            $stmt->fetchAll()
        );
    }

    /**
     * Records a voter's full ranking (best first). Closes the showdown when
     * every voter who joined has submitted. Returns true if it closed.
     *
     * @param list<string> $order
     */
    public function submit(int $showdownId, int $voterId, array $order): bool
    {
        $this->db->beginTransaction();
        try {
            $state = $this->db->prepare('SELECT status, voting_started FROM showdowns WHERE showdown_id = ?');
            $state->execute([$showdownId]);
            $row = $state->fetch();
            if (!$row || $row['status'] !== 'open') {
                throw new HttpException(409, 'This showdown has already ended.');
            }
            if ((int) $row['voting_started'] !== 1) {
                throw new HttpException(409, 'Voting has not started yet. Wait for the host to start it.');
            }

            $items = $this->itemNames($showdownId);
            if (count($order) !== count($items) || array_diff($items, $order) !== [] || count(array_unique($order)) !== count($order)) {
                throw new HttpException(400, 'Your ranking must include every item exactly once.');
            }

            $mark = $this->db->prepare(
                'UPDATE showdown_voters SET submitted_at = CURRENT_TIMESTAMP WHERE voter_id = ? AND showdown_id = ? AND submitted_at IS NULL'
            );
            $mark->execute([$voterId, $showdownId]);
            if ($mark->rowCount() !== 1) {
                throw new HttpException(409, 'You have already submitted your ranking.');
            }

            $insert = $this->db->prepare('INSERT INTO showdown_rankings (voter_id, file_name, position) VALUES (?, ?, ?)');
            foreach ($order as $i => $file) {
                $insert->execute([$voterId, $file, $i + 1]);
            }

            $pending = $this->db->prepare('SELECT COUNT(*) FROM showdown_voters WHERE showdown_id = ? AND submitted_at IS NULL');
            $pending->execute([$showdownId]);
            $closed = (int) $pending->fetchColumn() === 0 && $this->close($showdownId);

            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        return $closed;
    }

    // ---- Results ----

    /**
     * Tallies the submitted rankings and closes the showdown. Voters who
     * haven't submitted are ignored. Returns false if nobody has submitted
     * (or it's already closed). Safe to call inside a transaction or alone.
     */
    public function close(int $showdownId): bool
    {
        $own = !$this->db->inTransaction();
        if ($own) {
            $this->db->beginTransaction();
        }

        try {
            $flip = $this->db->prepare("UPDATE showdowns SET status = 'closed' WHERE showdown_id = ? AND status = 'open'");
            $flip->execute([$showdownId]);

            $rankings = $this->db->prepare(
                'SELECT r.file_name, r.position FROM showdown_rankings r
                 JOIN showdown_voters v ON v.voter_id = r.voter_id
                 WHERE v.showdown_id = ? AND v.submitted_at IS NOT NULL'
            );
            $rankings->execute([$showdownId]);
            $votes = $rankings->fetchAll();

            // Nobody submitted, or someone else already closed it
            if ($flip->rowCount() !== 1 || $votes === []) {
                if ($own) {
                    $this->db->rollBack();
                } elseif ($flip->rowCount() === 1) {
                    $this->db->prepare("UPDATE showdowns SET status = 'open' WHERE showdown_id = ?")->execute([$showdownId]);
                }
                return false;
            }

            $names = $this->itemNames($showdownId);
            $total = count($names);
            $score = [];
            foreach ($names as $i => $name) {
                $score[$name] = ['name' => $name, 'order' => $i, 'points' => 0, 'firsts' => 0];
            }
            foreach ($votes as $vote) {
                $score[$vote['file_name']]['points'] += $total - (int) $vote['position'] + 1;
                $score[$vote['file_name']]['firsts'] += (int) $vote['position'] === 1 ? 1 : 0;
            }

            // Most points, then most 1st places, then original S-tier order
            $ranked = array_values($score);
            usort($ranked, static fn (array $a, array $b): int =>
                [$b['points'], $b['firsts'], $a['order']] <=> [$a['points'], $a['firsts'], $b['order']]);

            $update = $this->db->prepare('UPDATE showdown_items SET points = ?, final_rank = ? WHERE showdown_id = ? AND file_name = ?');
            foreach ($ranked as $i => $row) {
                $update->execute([$row['points'], $i + 1, $showdownId, $row['name']]);
            }

            // Only the latest result is kept per list
            $this->db->prepare(
                "DELETE FROM showdowns WHERE status = 'closed' AND kind = 'final' AND showdown_id <> ?
                 AND list_id = (SELECT list_id FROM showdowns WHERE showdown_id = ?)"
            )->execute([$showdownId, $showdownId]);

            if ($own) {
                $this->db->commit();
            }
        } catch (\Throwable $e) {
            if ($own && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }

        return true;
    }

    /**
     * Results of a closed showdown, best first, skipping files since deleted
     * from the list.
     *
     * @return list<array{file_name: string, points: int, rank: int}>
     */
    public function results(int $showdownId): array
    {
        $stmt = $this->db->prepare(
            'SELECT i.file_name, i.points, i.final_rank FROM showdown_items i
             JOIN showdowns s ON s.showdown_id = i.showdown_id
             JOIN list_files f ON f.list_id = s.list_id AND f.file_name = i.file_name
             WHERE i.showdown_id = ? AND s.status = \'closed\' ORDER BY i.final_rank'
        );
        $stmt->execute([$showdownId]);

        return array_map(
            static fn (array $r): array => ['file_name' => $r['file_name'], 'points' => (int) $r['points'], 'rank' => (int) $r['final_rank']],
            $stmt->fetchAll()
        );
    }

    /** The list's latest closed showdown, split into the top 3 and the rest; null if none. */
    public function latestResultsForList(int $listId): ?array
    {
        $stmt = $this->db->prepare("SELECT showdown_id FROM showdowns WHERE list_id = ? AND kind = 'final' AND status = 'closed' ORDER BY showdown_id DESC LIMIT 1");
        $stmt->execute([$listId]);
        $id = $stmt->fetchColumn();
        if ($id === false) {
            return null;
        }

        $results = $this->results((int) $id);

        return $results === [] ? null : ['top' => array_slice($results, 0, 3), 'others' => array_slice($results, 3)];
    }

    /** A random four-digit code no other room has, finished ones included: their results stay at that address. */
    private function newCode(): string
    {
        for ($try = 0; $try < 200; $try++) {
            $code = sprintf('%04d', random_int(0, self::CODES - 1));
            if ($this->byCode($code) === null) {
                return $code;
            }
        }

        throw new HttpException(503, 'No room codes are free right now. Try again later.');
    }

    /** Who a join attempt counts against: the IP address, or its /64 for IPv6, where one person has the whole block. */
    private static function client(string $ip): string
    {
        $packed = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? inet_pton($ip) : false;

        return hash('sha256', $packed === false ? $ip : bin2hex(substr($packed, 0, 8)));
    }
}
