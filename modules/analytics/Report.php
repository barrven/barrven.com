<?php

declare(strict_types=1);

namespace Modules\Analytics;

use Core\Db;
use PDO;

/**
 * Reads visitor stats for the admin dashboard over a range of days.
 *
 * Counting rules (the dashboard repeats them for the reader):
 *  - Visitors: people who accepted cookies are recognised by their visitor
 *    cookie, so they count once however often they come. People who didn't
 *    are recognised by a hash that changes daily, so they count once per day.
 *  - Returning visitor: someone with cookies who has had more than one visit.
 *  - Visit: views by one visitor with no gap over 30 minutes. Its first view is
 *    the landing page and carries the source (referrer, campaign).
 *  - Bounce: a visit with one page view.
 *  - Time on page: time the tab was visible and in use (see visit.js), averaged
 *    over the views that reported it.
 *
 * Every count reads counted_views, which leaves out stored views from IP
 * addresses the owner excluded (IpLabels).
 */
final class Report
{
    public const RANGES = ['today' => 'Today', '7d' => '7 days', '30d' => '30 days', '90d' => '90 days', '12m' => '12 months'];
    public const DEFAULT_RANGE = '30d';
    private const DAYS = ['today' => 1, '7d' => 7, '30d' => 30, '90d' => 90, '12m' => 365];
    private const BREAKDOWNS = ['country', 'device', 'browser', 'os', 'lang'];
    public const ACTIVE_SECONDS = 300;

    private PDO $db;

    public function __construct(
        public readonly string $range,
        public readonly string $from,       // first day, YYYY-MM-DD
        public readonly string $to,         // last day, inclusive
        public readonly string $prevFrom,   // the same number of days just before
        public readonly string $prevTo,
        ?PDO $db = null,
    ) {
        $this->db = $db ?? Db::module('analytics');
    }

    /** Unknown range keys fall back to the default. */
    public static function forRange(string $range, int $now, ?PDO $db = null): self
    {
        $range = isset(self::DAYS[$range]) ? $range : self::DEFAULT_RANGE;
        $days = self::DAYS[$range];
        $today = (new \DateTimeImmutable('@' . $now))->setTimezone(new \DateTimeZone(date_default_timezone_get()))->setTime(0, 0);
        $from = $today->modify('-' . ($days - 1) . ' days');

        return new self(
            $range,
            $from->format('Y-m-d'),
            $today->format('Y-m-d'),
            $from->modify("-$days days")->format('Y-m-d'),
            $from->modify('-1 day')->format('Y-m-d'),
            $db,
        );
    }

    /** Everything the dashboard shows, in one array. */
    public function dashboard(int $now): array
    {
        return [
            'range' => $this->range,
            'from' => $this->from,
            'to' => $this->to,
            'since' => $this->since(),
            'active' => $this->activeNow($now),
            'totals' => $this->totals($this->from, $this->to),
            'returning' => $this->returning($this->from, $this->to),
            'previous_returning' => $this->returning($this->prevFrom, $this->prevTo),
            'recent' => $this->recentVisits(),
            // Today so far is compared with yesterday up to the same time, not all of yesterday.
            'previous' => $this->totals($this->prevFrom, $this->prevTo, $this->range === 'today' ? $now - 86400 : null),
            'series' => $this->series($now),
            'hours' => $this->hours(),
            'pages' => $this->pages(),
            'entries' => $this->entries(),
            'channels' => $this->channels(),
            'referrers' => $this->referrers(),
            'campaigns' => $this->campaigns(),
            'countries' => $this->breakdown('country'),
            'devices' => $this->breakdown('device'),
            'browsers' => $this->breakdown('browser'),
            'systems' => $this->breakdown('os'),
            'languages' => $this->breakdown('lang'),
            'ratings' => $this->ratings(),
        ];
    }

    /** @return array{views:int, visitors:int, visits:int, bounces:int, bounce_rate:?float, views_per_visit:?float, avg_ms:?int, avg_visit_ms:?int, consent_rate:?float} */
    public function totals(string $from, string $to, ?int $until = null): array
    {
        $cut = $until === null ? '' : ' AND ts <= :until';
        $extra = $until === null ? [] : [':until' => $until];
        $views = $this->row(
            "SELECT COUNT(*) AS views, COUNT(DISTINCT visitor) AS visitors, AVG(NULLIF(engaged_ms, 0)) AS avg_ms
             FROM counted_views WHERE day BETWEEN :from AND :to$cut",
            $from, $to, $extra
        );
        $visits = $this->row(
            "SELECT COUNT(*) AS visits, COALESCE(SUM(n = 1), 0) AS bounces, AVG(NULLIF(total_ms, 0)) AS avg_visit_ms,
                    COALESCE(SUM(consented), 0) AS consented
             FROM (SELECT COUNT(*) AS n, SUM(engaged_ms) AS total_ms, MAX(consent) AS consented
                   FROM counted_views WHERE day BETWEEN :from AND :to$cut GROUP BY visit_id)",
            $from, $to, $extra
        );
        $count = (int) $visits['visits'];

        return [
            'views' => (int) $views['views'],
            'visitors' => (int) $views['visitors'],
            'visits' => $count,
            'bounces' => (int) $visits['bounces'],
            'bounce_rate' => $count > 0 ? (float) ((int) $visits['bounces'] / $count) : null,
            'views_per_visit' => $count > 0 ? (float) ((int) $views['views'] / $count) : null,
            'avg_ms' => $views['avg_ms'] === null ? null : (int) round((float) $views['avg_ms']),
            'avg_visit_ms' => $visits['avg_visit_ms'] === null ? null : (int) round((float) $visits['avg_visit_ms']),
            'consent_rate' => $count > 0 ? (float) ((int) $visits['consented'] / $count) : null, // share of visits that accepted cookies
        ];
    }

    /**
     * Returning visitors among those who accepted cookies (the only ones who can
     * be recognised across days): visitors in the range with more than one
     * visit, counting visits up to the end of the range.
     *
     * @return array{visitors: int, returning: int, rate: ?float}
     */
    public function returning(string $from, string $to): array
    {
        $row = $this->row(
            'SELECT COUNT(*) AS visitors, COALESCE(SUM(visits > 1), 0) AS returners FROM (
                SELECT v.visitor, (SELECT COUNT(DISTINCT f.visit_id) FROM counted_views f WHERE f.visitor = v.visitor AND f.day <= :to) AS visits
                FROM counted_views v WHERE v.day BETWEEN :from AND :to AND v.consent = 1 GROUP BY v.visitor
            )',
            $from, $to
        );
        $visitors = (int) $row['visitors'];

        return ['visitors' => $visitors, 'returning' => (int) $row['returners'], 'rate' => $visitors > 0 ? (float) ((int) $row['returners'] / $visitors) : null];
    }

    /**
     * The latest visits, newest first, with who (IP and returning status when
     * the visitor accepted cookies), where from, on what, and the pages viewed.
     *
     * @return list<array{ts: int, consent: bool, returning: bool, ip: ?string, ip_label: ?string, country: string, device: string,
     *                    browser: string, os: string, referrer: string, channel: string, utm_source: string,
     *                    duration_ms: int, pages: list<array{path: string, title: ?string, engaged_ms: int}>}>
     */
    public function recentVisits(int $limit = 25): array
    {
        $visits = $this->rows(
            'SELECT e.id, e.ts, e.visitor, e.consent, e.ip, l.label AS ip_label, e.country, e.device, e.browser, e.os, e.referrer, e.channel, e.utm_source,
                    (SELECT COUNT(*) FROM counted_views p WHERE p.visitor = e.visitor AND p.ts < e.ts AND p.visit_id <> e.id) > 0 AS seen_before
             FROM counted_views e LEFT JOIN ip_labels l ON l.ip = e.ip
             WHERE e.day BETWEEN :from AND :to AND e.id = e.visit_id
             ORDER BY e.ts DESC, e.id DESC LIMIT :limit',
            $limit
        );
        if ($visits === []) {
            return [];
        }

        $ids = array_map(static fn (array $v): int => (int) $v['id'], $visits);
        $pages = [];
        $query = $this->db->query(
            'SELECT v.visit_id, v.path, t.title, v.engaged_ms FROM counted_views v LEFT JOIN titles t ON t.path = v.path
             WHERE v.visit_id IN (' . implode(',', $ids) . ') ORDER BY v.ts, v.id'
        );
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $page) {
            $pages[(int) $page['visit_id']][] = [
                'path' => (string) $page['path'],
                'title' => $page['title'] === null ? null : (string) $page['title'],
                'engaged_ms' => (int) $page['engaged_ms'],
            ];
        }

        return array_map(static function (array $v) use ($pages): array {
            $list = $pages[(int) $v['id']] ?? [];

            return [
                'ts' => (int) $v['ts'],
                'consent' => (bool) $v['consent'],
                'returning' => (bool) $v['consent'] && (bool) $v['seen_before'],
                'ip' => $v['ip'] === null ? null : (string) $v['ip'],
                'ip_label' => $v['ip_label'] === null || $v['ip_label'] === '' ? null : (string) $v['ip_label'],
                'country' => (string) $v['country'],
                'device' => (string) $v['device'],
                'browser' => (string) $v['browser'],
                'os' => (string) $v['os'],
                'referrer' => (string) $v['referrer'],
                'channel' => (string) $v['channel'],
                'utm_source' => (string) $v['utm_source'],
                'duration_ms' => array_sum(array_column($list, 'engaged_ms')),
                'pages' => $list,
            ];
        }, $visits);
    }

    /**
     * Visitors and views per day, or per hour when the range is one day. Every
     * day or hour is present, with zeros where nothing happened; hours that
     * haven't happened yet (after $now, today) are null.
     *
     * @return list<array{key: string, visitors: ?int, views: ?int}>
     */
    public function series(?int $now = null): array
    {
        $hourly = $this->from === $this->to;
        $rows = $this->rows(
            $hourly
                ? 'SELECT hour AS k, COUNT(DISTINCT visitor) AS visitors, COUNT(*) AS views FROM counted_views WHERE day BETWEEN :from AND :to GROUP BY hour'
                : 'SELECT day AS k, COUNT(DISTINCT visitor) AS visitors, COUNT(*) AS views FROM counted_views WHERE day BETWEEN :from AND :to GROUP BY day'
        );
        $found = [];
        foreach ($rows as $row) {
            $found[(string) $row['k']] = $row;
        }

        $keys = [];
        if ($hourly) {
            $keys = array_map('strval', range(0, 23));
        } else {
            for ($day = new \DateTimeImmutable($this->from); $day->format('Y-m-d') <= $this->to; $day = $day->modify('+1 day')) {
                $keys[] = $day->format('Y-m-d');
            }
        }

        $lastHour = $hourly && $now !== null && date('Y-m-d', $now) === $this->to ? (int) date('G', $now) : 23;

        return array_map(static fn (string $k): array => $hourly && (int) $k > $lastHour
            ? ['key' => $k, 'visitors' => null, 'views' => null]
            : ['key' => $k, 'visitors' => (int) ($found[$k]['visitors'] ?? 0), 'views' => (int) ($found[$k]['views'] ?? 0)],
            $keys);
    }

    /** Views per hour of the day (site timezone), all 24 hours. @return list<int> */
    public function hours(): array
    {
        $hours = array_fill(0, 24, 0);
        foreach ($this->rows('SELECT hour, COUNT(*) AS views FROM counted_views WHERE day BETWEEN :from AND :to GROUP BY hour') as $row) {
            $hours[(int) $row['hour']] = (int) $row['views'];
        }

        return $hours;
    }

    /** @return list<array{path: string, title: ?string, views: int, visitors: int, avg_ms: ?int, avg_scroll: ?int}> */
    public function pages(int $limit = 10): array
    {
        $rows = $this->rows(
            'SELECT v.path, t.title, COUNT(*) AS views, COUNT(DISTINCT v.visitor) AS visitors,
                    AVG(NULLIF(v.engaged_ms, 0)) AS avg_ms, AVG(NULLIF(v.scroll, 0)) AS avg_scroll
             FROM counted_views v LEFT JOIN titles t ON t.path = v.path
             WHERE v.day BETWEEN :from AND :to
             GROUP BY v.path ORDER BY views DESC, v.path LIMIT :limit',
            $limit
        );

        return array_map(static fn (array $r): array => [
            'path' => (string) $r['path'],
            'title' => $r['title'] === null ? null : (string) $r['title'],
            'views' => (int) $r['views'],
            'visitors' => (int) $r['visitors'],
            'avg_ms' => $r['avg_ms'] === null ? null : (int) round((float) $r['avg_ms']),
            'avg_scroll' => $r['avg_scroll'] === null ? null : (int) round((float) $r['avg_scroll']),
        ], $rows);
    }

    /** Landing pages: where visits start. @return list<array{path: string, title: ?string, visits: int, bounce_rate: float}> */
    public function entries(int $limit = 10): array
    {
        $rows = $this->rows(
            'SELECT e.path, t.title, COUNT(*) AS visits, SUM(c.n = 1) AS bounces
             FROM counted_views e
             JOIN (SELECT visit_id, COUNT(*) AS n FROM counted_views WHERE day BETWEEN :from AND :to GROUP BY visit_id) c ON c.visit_id = e.id
             LEFT JOIN titles t ON t.path = e.path
             WHERE e.day BETWEEN :from AND :to
             GROUP BY e.path ORDER BY visits DESC, e.path LIMIT :limit',
            $limit
        );

        return array_map(static fn (array $r): array => [
            'path' => (string) $r['path'],
            'title' => $r['title'] === null ? null : (string) $r['title'],
            'visits' => (int) $r['visits'],
            'bounce_rate' => (float) ((int) $r['bounces'] / max(1, (int) $r['visits'])),
        ], $rows);
    }

    /** Visits by channel (direct, search, social, ai, referral, campaign). @return list<array{label: string, value: int}> */
    public function channels(): array
    {
        return $this->pairs(
            'SELECT channel AS label, COUNT(*) AS value FROM counted_views
             WHERE day BETWEEN :from AND :to AND id = visit_id GROUP BY channel ORDER BY value DESC, channel'
        );
    }

    /** Visits by referring site, merged by name (google.com and google.ca are both Google). @return list<array{label: string, value: int}> */
    public function referrers(int $limit = 10): array
    {
        $merged = [];
        $rows = $this->pairs(
            "SELECT referrer AS label, COUNT(*) AS value FROM counted_views
             WHERE day BETWEEN :from AND :to AND id = visit_id AND referrer <> ''
             GROUP BY referrer ORDER BY value DESC LIMIT 500"
        );
        foreach ($rows as $row) {
            $name = Source::name($row['label']);
            $merged[$name] = ($merged[$name] ?? 0) + $row['value'];
        }
        arsort($merged);

        return array_slice(array_map(static fn (string $label, int $value): array => ['label' => $label, 'value' => $value], array_keys($merged), $merged), 0, $limit);
    }

    /** @return list<array{source: string, medium: string, campaign: string, visits: int}> */
    public function campaigns(int $limit = 10): array
    {
        $rows = $this->rows(
            "SELECT utm_source, utm_medium, utm_campaign, COUNT(*) AS visits FROM counted_views
             WHERE day BETWEEN :from AND :to AND id = visit_id AND channel = 'campaign'
             GROUP BY utm_source, utm_medium, utm_campaign ORDER BY visits DESC LIMIT :limit",
            $limit
        );

        return array_map(static fn (array $r): array => [
            'source' => (string) $r['utm_source'],
            'medium' => (string) $r['utm_medium'],
            'campaign' => (string) $r['utm_campaign'],
            'visits' => (int) $r['visits'],
        ], $rows);
    }

    /** Unique visitors by country, device, browser, os or lang. @return list<array{label: string, value: int}> */
    public function breakdown(string $column, int $limit = 10): array
    {
        if (!in_array($column, self::BREAKDOWNS, true)) {
            throw new \InvalidArgumentException("Unknown breakdown: $column");
        }

        return $this->pairs(
            "SELECT $column AS label, COUNT(DISTINCT visitor) AS value FROM counted_views
             WHERE day BETWEEN :from AND :to GROUP BY $column ORDER BY value DESC, $column LIMIT :limit",
            $limit
        );
    }

    /**
     * Quiz question ratings whose latest change falls in the range: totals, and
     * the most-rated questions (ties: more thumbs down first, then most recent).
     *
     * @return array{up: int, down: int, raters: int,
     *               questions: list<array{course: string, lesson: string, lesson_title: string, question: string, up: int, down: int}>}
     */
    public function ratings(int $limit = 20): array
    {
        $totals = $this->row(
            "SELECT COALESCE(SUM(rating = 'up'), 0) AS up, COALESCE(SUM(rating = 'down'), 0) AS down, COUNT(DISTINCT visitor) AS raters
             FROM quiz_ratings WHERE day BETWEEN :from AND :to",
            $this->from, $this->to
        );
        $rows = $this->rows(
            "SELECT MAX(course) AS course, MAX(lesson) AS lesson, MAX(lesson_title) AS lesson_title, MAX(question) AS question,
                    SUM(rating = 'up') AS up, SUM(rating = 'down') AS down
             FROM quiz_ratings WHERE day BETWEEN :from AND :to
             GROUP BY question_key ORDER BY COUNT(*) DESC, SUM(rating = 'down') DESC, MAX(ts) DESC LIMIT :limit",
            $limit
        );

        return [
            'up' => (int) $totals['up'],
            'down' => (int) $totals['down'],
            'raters' => (int) $totals['raters'],
            'questions' => array_map(static fn (array $r): array => [
                'course' => (string) $r['course'],
                'lesson' => (string) $r['lesson'],
                'lesson_title' => (string) $r['lesson_title'],
                'question' => (string) $r['question'],
                'up' => (int) $r['up'],
                'down' => (int) $r['down'],
            ], $rows),
        ];
    }

    /** Visitors with a view or beacon in the last five minutes. */
    public function activeNow(int $now): int
    {
        $query = $this->db->prepare('SELECT COUNT(DISTINCT visitor) FROM counted_views WHERE updated_at >= :since');
        $query->bindValue(':since', $now - self::ACTIVE_SECONDS, PDO::PARAM_INT);
        $query->execute();

        return (int) $query->fetchColumn();
    }

    /** First day with any data, or null before the first visit. */
    public function since(): ?string
    {
        $day = $this->db->query('SELECT MIN(day) FROM views')->fetchColumn();

        return is_string($day) ? $day : null;
    }

    // ------------------------------------------------------------------ helpers

    /** @return list<array<string, mixed>> */
    /** @param array<string, int> $extra more integer bindings */
    private function rows(string $sql, ?int $limit = null, ?string $from = null, ?string $to = null, array $extra = []): array
    {
        $query = $this->db->prepare($sql);
        $query->bindValue(':from', $from ?? $this->from);
        $query->bindValue(':to', $to ?? $this->to);
        foreach ($extra as $name => $value) {
            $query->bindValue($name, $value, PDO::PARAM_INT);
        }
        if ($limit !== null) {
            $query->bindValue(':limit', $limit, PDO::PARAM_INT);
        }
        $query->execute();

        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    private function row(string $sql, string $from, string $to, array $extra = []): array
    {
        return $this->rows($sql, null, $from, $to, $extra)[0] ?? [];
    }

    /** @return list<array{label: string, value: int}> */
    private function pairs(string $sql, ?int $limit = null): array
    {
        return array_map(
            static fn (array $r): array => ['label' => (string) $r['label'], 'value' => (int) $r['value']],
            $this->rows($sql, $limit)
        );
    }
}
