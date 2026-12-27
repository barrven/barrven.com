<?php

declare(strict_types=1);

namespace Modules\Quiz;

use PDO;

/**
 * Every question the generator has served, with its ratings, review flags,
 * comments and links to similar questions (decisions.md D27).
 *
 * Exact repeats (same wording, options and answer in the same lesson) are one
 * row. Reworded ones are separate rows joined by a 'same' link; `group()` is
 * everything reachable through those links. Links never cross courses, so a
 * private course's questions stay with it.
 */
final class QuestionStore
{
    public const RATINGS = ['up', 'down'];
    public const MAX_COMMENT = 1000;
    public const COMMENTS_PER_HOUR = 10;
    public const COMMENTS_SHOWN = 100;
    /** Older questions a new one is compared with. */
    public const CANDIDATES = 12;
    public const COMPARE_TRIES = 3;
    private const COMPARE_RETRY_AFTER = 120;
    private const SEARCH_TERMS = 40;

    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * Save a served question, or count it again if this lesson already has it,
     * and link a new one to the ones it resembles by its words.
     *
     * @param array{course:string,lesson:string,title:string} $lesson from CourseStore::lesson()
     * @param array<string,mixed> $question one that passed QuizGenerator::isValidQuestion()
     */
    public function save(array $lesson, array $question, int $now): int
    {
        $options = array_map(static fn (array $o): array => ['id' => (int) $o['id'], 'optionText' => (string) $o['optionText']], $question['options']);
        $correct = (int) $question['correct_answer'];
        $key = self::key((string) $question['questionText'], $options, $correct);

        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $courseId = (int) $this->run('SELECT course_id FROM courses WHERE slug = :slug', ['slug' => $lesson['course']])->fetchColumn();
            $where = ['course' => $courseId, 'lesson' => $lesson['lesson'], 'key' => $key];
            $id = (int) $this->run('SELECT question_id FROM questions WHERE course_id = :course AND lesson = :lesson AND question_key = :key', $where)->fetchColumn();
            if ($id !== 0) {
                $this->run('UPDATE questions SET times_served = times_served + 1, last_served_at = :now WHERE question_id = :id', ['now' => $now, 'id' => $id]);
            } else {
                $this->run(
                    'INSERT INTO questions (course_id, lesson, lesson_title, question_key, question_text, options, correct_option, explanation, first_served_at, last_served_at)
                     VALUES (:course, :lesson, :title, :key, :text, :options, :correct, :explanation, :now, :now2)',
                    $where + [
                        'title' => $lesson['title'],
                        'text' => trim((string) $question['questionText']),
                        'options' => json_encode($options, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                        'correct' => $correct,
                        'explanation' => (string) $question['answerExplanationText'],
                        'now' => $now,
                        'now2' => $now,
                    ],
                );
                $id = (int) $this->db->lastInsertId();
                $this->index($id, $now);
            }
            $this->db->exec('COMMIT');

            return $id;
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    /**
     * The same question however it is punctuated, spaced or shuffled: a hash of
     * the wording, the options in a fixed order, and which one is right.
     *
     * @param list<array{id:int,optionText:string}> $options
     */
    private static function key(string $text, array $options, int $correct): string
    {
        $texts = array_map(self::normalize(...), array_column($options, 'optionText', 'id'));
        $answer = $texts[$correct] ?? '';
        sort($texts, SORT_STRING);

        return hash('sha256', json_encode([self::normalize($text), $texts, $answer], JSON_THROW_ON_ERROR));
    }

    /** Lower case, single spaces, no punctuation at the ends. Symbols inside stay: "C++" is not "C". */
    private static function normalize(string $text): string
    {
        $text = (string) preg_replace('/[\s\p{Z}]+/u', ' ', mb_strtolower($text));

        return trim($text, " .?!:;,\"'");
    }

    private function index(int $id, int $now): void
    {
        $question = $this->find($id) ?? throw new \LogicException('The question was just saved.');
        $candidates = $this->candidates($question);
        $this->run('INSERT INTO question_search (rowid, body) VALUES (:id, :body)', ['id' => $id, 'body' => $question['text'] . "\n" . $question['answer']]);
        foreach ($candidates as $other) {
            $match = Similarity::compare($question, $other);
            if ($match['kind'] !== null) {
                $this->link($id, $other['id'], $match['kind'], 'words', $match['score'], $now);
            }
        }
    }

    /**
     * Questions of the same course that share the most telling words with this
     * one, best first.
     *
     * @param array<string,mixed> $question from find()
     * @return list<array<string,mixed>>
     */
    public function candidates(array $question): array
    {
        $terms = array_slice(Similarity::terms($question['text'] . ' ' . $question['answer']), 0, self::SEARCH_TERMS);
        if ($terms === []) {
            return [];
        }
        // Terms are letters and digits only (Similarity::terms); the quotes keep words like OR from being operators.
        $match = implode(' OR ', array_map(static fn (string $t): string => '"' . $t . '"' . (mb_strlen($t) > 3 ? '*' : ''), $terms));

        return array_map(self::shape(...), $this->run(
            'SELECT q.*, c.slug AS course, c.title AS course_title
             FROM question_search s JOIN questions q ON q.question_id = s.rowid JOIN courses c ON c.course_id = q.course_id
             WHERE question_search MATCH :match AND q.course_id = :course AND q.question_id <> :id
             ORDER BY bm25(question_search) LIMIT :limit',
            ['match' => $match, 'course' => $question['course_id'], 'id' => $question['id'], 'limit' => self::CANDIDATES],
        )->fetchAll(PDO::FETCH_ASSOC));
    }

    private function link(int $a, int $b, string $kind, string $source, float $score, int $now): void
    {
        $this->db->prepare(
            'INSERT INTO question_links (question_a, question_b, kind, source, score, created_at) VALUES (?, ?, ?, ?, ?, ?)
             ON CONFLICT (question_a, question_b) DO UPDATE SET kind = excluded.kind, source = excluded.source, score = excluded.score, created_at = excluded.created_at'
        )->execute([min($a, $b), max($a, $b), $kind, $source, $score, $now]);
    }

    /**
     * Take one question whose meaning still has to be compared: $id itself, or
     * else one in the same course left over from a failed or abandoned try.
     *
     * @return array<string,mixed>|null
     */
    public function claimForCompare(int $id, int $now): ?array
    {
        $claimed = $this->run(
            'UPDATE questions SET compare_tries = compare_tries + 1, compare_at = :now
             WHERE question_id = (
                 SELECT question_id FROM questions
                 WHERE course_id = (SELECT course_id FROM questions WHERE question_id = :id)
                   AND compared = 0 AND compare_tries < :tries AND compare_at <= :before
                 ORDER BY question_id = :id2 DESC, question_id LIMIT 1)
             RETURNING question_id',
            ['now' => $now, 'id' => $id, 'tries' => self::COMPARE_TRIES, 'before' => $now - self::COMPARE_RETRY_AFTER, 'id2' => $id],
        )->fetchAll(PDO::FETCH_COLUMN);

        return $claimed === [] ? null : $this->find((int) $claimed[0]);
    }

    /**
     * Replace the links between a question and the candidates the model was
     * shown with the model's verdicts. No verdict means not alike.
     *
     * @param list<array<string,mixed>> $candidates the ones shown
     * @param array<int,string> $verdicts candidate id => 'same' | 'related'
     */
    public function applyVerdicts(array $question, array $candidates, array $verdicts, int $now): void
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            // Deleted with its course while the model was thinking? Then there is nothing to link.
            foreach ($this->find($question['id']) === null ? [] : $candidates as $other) {
                $kind = $verdicts[$other['id']] ?? null;
                if ($kind === null) {
                    $this->run('DELETE FROM question_links WHERE question_a = :a AND question_b = :b',
                        ['a' => min($question['id'], $other['id']), 'b' => max($question['id'], $other['id'])]);
                } else {
                    $this->link($question['id'], $other['id'], $kind, 'model', Similarity::compare($question, $other)['score'], $now);
                }
            }
            $this->run('UPDATE questions SET compared = 1 WHERE question_id = :id', ['id' => $question['id']]);
            $this->db->exec('COMMIT');
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    /** @return array<string,mixed>|null */
    public function find(int $id): ?array
    {
        $row = $this->run(
            'SELECT q.*, c.slug AS course, c.title AS course_title FROM questions q JOIN courses c ON c.course_id = q.course_id WHERE q.question_id = :id',
            ['id' => $id],
        )->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : self::shape($row);
    }

    /** @return array<string,mixed> */
    private static function shape(array $row): array
    {
        $options = json_decode((string) $row['options'], true) ?: [];

        return [
            'id' => (int) $row['question_id'],
            'course_id' => (int) $row['course_id'],
            'course' => (string) $row['course'],
            'course_title' => (string) $row['course_title'],
            'lesson' => (string) $row['lesson'],
            'lesson_title' => (string) $row['lesson_title'],
            'text' => (string) $row['question_text'],
            'options' => $options,
            'correct' => (int) $row['correct_option'],
            'answer' => (string) (array_column($options, 'optionText', 'id')[(int) $row['correct_option']] ?? ''),
            'explanation' => (string) $row['explanation'],
            'times_served' => (int) $row['times_served'],
            'first_served_at' => (int) $row['first_served_at'],
            'last_served_at' => (int) $row['last_served_at'],
            'compared' => (int) $row['compared'] === 1,
        ];
    }

    /**
     * The question and every rewording of it: all reachable through 'same' links.
     *
     * @return list<int>
     */
    public function group(int $id): array
    {
        return array_map('intval', $this->run(
            "WITH RECURSIVE grp(id) AS (
                 SELECT :id
                 UNION
                 SELECT CASE WHEN l.question_a = grp.id THEN l.question_b ELSE l.question_a END
                 FROM grp JOIN question_links l ON l.question_a = grp.id OR l.question_b = grp.id
                 WHERE l.kind = 'same')
             SELECT id FROM grp ORDER BY id",
            ['id' => $id],
        )->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Questions linked directly to this one, plus the rest of its group, the
     * rewordings first.
     *
     * @return list<array<string,mixed>> find() rows with 'kind' and 'source' ('group' = reached through another rewording)
     */
    public function neighbours(int $id): array
    {
        $links = [];
        foreach ($this->run(
            'SELECT question_a, question_b, kind, source, score FROM question_links WHERE question_a = :a OR question_b = :b
             ORDER BY kind DESC, score DESC',
            ['a' => $id, 'b' => $id],
        )->fetchAll(PDO::FETCH_ASSOC) as $l) {
            $other = (int) $l['question_a'] === $id ? (int) $l['question_b'] : (int) $l['question_a'];
            $links[$other] = ['kind' => (string) $l['kind'], 'source' => (string) $l['source']];
        }
        foreach ($this->group($id) as $other) {
            if ($other !== $id && ($links[$other]['kind'] ?? '') !== 'same') {
                $links[$other] = ['kind' => 'same', 'source' => 'group'];
            }
        }
        uasort($links, static fn (array $x, array $y): int => strcmp($y['kind'], $x['kind']));

        $out = [];
        foreach ($links as $other => $link) {
            $question = $this->find($other);
            if ($question !== null) {
                $out[] = $question + $link;
            }
        }

        return $out;
    }

    /** One voter's thumb on a question; null removes it. */
    public function rate(int $id, string $voter, ?string $rating, int $now): void
    {
        if ($rating !== null && !in_array($rating, self::RATINGS, true)) {
            throw new \InvalidArgumentException('Unknown rating.');
        }
        $this->vote($id, $voter, 'rating', $rating, $now);
    }

    /** One voter's "flag for review" on a question. */
    public function flag(int $id, string $voter, bool $flagged, int $now): void
    {
        $this->vote($id, $voter, 'flagged', (int) $flagged, $now);
    }

    /** @param 'rating'|'flagged' $column */
    private function vote(int $id, string $voter, string $column, string|int|null $value, int $now): void
    {
        $this->run(
            "INSERT INTO question_votes (question_id, voter, $column, updated_at) VALUES (:id, :voter, :value, :now)
             ON CONFLICT (question_id, voter) DO UPDATE SET $column = excluded.$column, updated_at = excluded.updated_at",
            ['id' => $id, 'voter' => $voter, 'value' => $value, 'now' => $now],
        );
        $this->run('DELETE FROM question_votes WHERE question_id = :id AND voter = :voter AND rating IS NULL AND flagged = 0', ['id' => $id, 'voter' => $voter]);
    }

    /**
     * @param list<int> $ids
     * @return array{up:int,down:int,flagged:int} totals over these questions
     */
    public function votes(array $ids): array
    {
        $in = implode(',', array_map('intval', $ids)) ?: '0';
        $row = $this->run("SELECT COALESCE(SUM(rating = 'up'), 0) AS up, COALESCE(SUM(rating = 'down'), 0) AS down, COALESCE(SUM(flagged), 0) AS flagged
                           FROM question_votes WHERE question_id IN ($in)")->fetch(PDO::FETCH_ASSOC);

        return array_map('intval', $row);
    }

    /**
     * Add a comment. Returns null, or why it was refused (safe to show).
     */
    public function comment(int $id, int $userId, string $username, string $body, int $now): ?string
    {
        // Control characters and invisible direction overrides have no place in a comment.
        $body = trim((string) preg_replace('/[^\P{C}\n\x{200D}]+/u', '', str_replace(["\r\n", "\r"], "\n", $body)));
        if ($body === '') {
            return 'Write something first.';
        }
        if (mb_strlen($body) > self::MAX_COMMENT) {
            return 'Keep a comment under ' . number_format(self::MAX_COMMENT) . ' characters.';
        }

        // One statement, so two requests at once can't both squeeze under the limit.
        $added = $this->run(
            'INSERT INTO question_comments (question_id, user_id, username, body, created_at)
             SELECT :id, :user, :name, :body, :now
             WHERE (SELECT COUNT(*) FROM question_comments WHERE user_id = :user2 AND created_at > :since) < :max',
            ['id' => $id, 'user' => $userId, 'name' => $username, 'body' => $body, 'now' => $now,
                'user2' => $userId, 'since' => $now - 3600, 'max' => self::COMMENTS_PER_HOUR],
        )->rowCount();

        return $added === 1 ? null : 'That is a lot of comments in an hour. Try again later.';
    }

    /**
     * Comments on these questions, oldest first (the newest COMMENTS_SHOWN).
     *
     * @param list<int> $ids
     * @return list<array{id:int,question_id:int,user_id:int,username:string,body:string,created_at:int}>
     */
    public function comments(array $ids): array
    {
        $in = implode(',', array_map('intval', $ids)) ?: '0';
        $rows = $this->run("SELECT * FROM question_comments WHERE question_id IN ($in) ORDER BY comment_id DESC LIMIT " . self::COMMENTS_SHOWN)->fetchAll(PDO::FETCH_ASSOC);

        return array_map(static fn (array $r): array => [
            'id' => (int) $r['comment_id'],
            'question_id' => (int) $r['question_id'],
            'user_id' => (int) $r['user_id'],
            'username' => (string) $r['username'],
            'body' => (string) $r['body'],
            'created_at' => (int) $r['created_at'],
        ], array_reverse($rows));
    }

    /** Delete a comment: the author's own, or anyone's when $userId is null (the admin). */
    public function deleteComment(int $commentId, ?int $userId): bool
    {
        return $this->run(
            'DELETE FROM question_comments WHERE comment_id = :id' . ($userId === null ? '' : ' AND user_id = :user'),
            ['id' => $commentId] + ($userId === null ? [] : ['user' => $userId]),
        )->rowCount() === 1;
    }

    /** Every comment an account wrote (account deletion). */
    public function deleteCommentsBy(int $userId): void
    {
        $this->run('DELETE FROM question_comments WHERE user_id = :user', ['user' => $userId]);
    }

    /** What the admin list can show, and how it can be ordered. */
    public const SHOW = [
        'rated' => '(up + down + flags) > 0',
        'up' => 'up > 0',
        'down' => 'down > 0',
        'flagged' => 'flags > 0',
        'commented' => 'comments > 0',
        'all' => '1',
    ];
    public const SORT = [
        'votes' => 'up + down + flags DESC, last_served_at DESC',
        'best' => 'up - down DESC, up DESC, last_served_at DESC',
        'worst' => 'down - up DESC, down DESC, last_served_at DESC',
        'new' => 'question_id DESC',
    ];

    /**
     * A page of questions for the admin.
     *
     * @param array{show:string,sort:string,course:string,q:string} $filter unknown values fall back to the first choice
     * @return array{items:list<array<string,mixed>>,matches:int}
     */
    public function list(array $filter, int $limit, int $offset): array
    {
        $where = [self::SHOW[$filter['show']] ?? self::SHOW['rated']];
        $params = [];
        if ($filter['course'] !== '') {
            $where[] = 'course = :course';
            $params['course'] = $filter['course'];
        }
        if ($filter['q'] !== '') {
            $where[] = "(question_text LIKE :q ESCAPE '\\' OR options LIKE :q2 ESCAPE '\\')";
            $params['q'] = $params['q2'] = '%' . addcslashes($filter['q'], '%_\\') . '%';
        }
        $from = "FROM (SELECT q.*, c.slug AS course, c.title AS course_title,
                    COALESCE(v.up, 0) AS up, COALESCE(v.down, 0) AS down, COALESCE(v.flags, 0) AS flags,
                    (SELECT COUNT(*) FROM question_comments m WHERE m.question_id = q.question_id) AS comments
                 FROM questions q JOIN courses c ON c.course_id = q.course_id
                 LEFT JOIN (SELECT question_id, SUM(rating = 'up') AS up, SUM(rating = 'down') AS down, SUM(flagged) AS flags
                            FROM question_votes GROUP BY question_id) v ON v.question_id = q.question_id)
                 WHERE " . implode(' AND ', $where);

        $rows = $this->run("SELECT * $from ORDER BY " . (self::SORT[$filter['sort']] ?? self::SORT['votes']) . ' LIMIT :limit OFFSET :offset',
            $params + ['limit' => $limit, 'offset' => $offset])->fetchAll(PDO::FETCH_ASSOC);

        return [
            'items' => array_map(fn (array $r): array => self::shape($r) + [
                'up' => (int) $r['up'],
                'down' => (int) $r['down'],
                'flagged' => (int) $r['flags'],
                'comments' => (int) $r['comments'],
                'rewordings' => count($this->group((int) $r['question_id'])) - 1,
            ], $rows),
            'matches' => (int) $this->run("SELECT COUNT(*) $from", $params)->fetchColumn(),
        ];
    }

    /** @return array{questions:int,rated:int,same:int,related:int,comments:int} */
    public function totals(): array
    {
        return array_map('intval', $this->run(
            "SELECT (SELECT COUNT(*) FROM questions) AS questions,
                    (SELECT COUNT(DISTINCT question_id) FROM question_votes) AS rated,
                    (SELECT COUNT(*) FROM question_links WHERE kind = 'same') AS same,
                    (SELECT COUNT(*) FROM question_links WHERE kind = 'related') AS related,
                    (SELECT COUNT(*) FROM question_comments) AS comments"
        )->fetch(PDO::FETCH_ASSOC));
    }

    /** @return array<string,string> slug => title of every course with saved questions */
    public function courses(): array
    {
        return $this->run('SELECT slug, title FROM courses WHERE course_id IN (SELECT course_id FROM questions) ORDER BY title')->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    /** @param array<string,string|int|null> $params integers are bound as integers (see the SQLite note in the root CLAUDE.md) */
    private function run(string $sql, array $params = []): \PDOStatement
    {
        $stmt = $this->db->prepare($sql);
        foreach ($params as $name => $value) {
            $stmt->bindValue($name, $value, match (true) {
                is_int($value) => PDO::PARAM_INT,
                $value === null => PDO::PARAM_NULL,
                default => PDO::PARAM_STR,
            });
        }
        $stmt->execute();

        return $stmt;
    }
}
