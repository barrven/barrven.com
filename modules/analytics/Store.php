<?php

declare(strict_types=1);

namespace Modules\Analytics;

use Core\Db;
use PDO;

/**
 * Writes visitor stats. Two kinds of visitor (see Core\Consent):
 *  - Accepted cookies: identified by the barrven_vid cookie, so returning
 *    visitors are recognised for 13 months; IP address and user agent are kept
 *    with each view and cleared after IP_RETAIN_DAYS.
 *  - Rejected or not answered: identified by a hash of IP + user agent keyed
 *    with a random salt that exists for one day and is then deleted. Same
 *    person, same day = same hash, so they are still counted; different days
 *    can't be linked, and nothing personal is stored.
 */
final class Store
{
    public const RETAIN_DAYS = 730;              // raw views older than two years are deleted
    public const IP_RETAIN_DAYS = 395;           // IP addresses and user agents are cleared after 13 months
    public const VISIT_GAP = 1800;               // 30 minutes without a view starts a new visit
    public const MAX_VIEWS_PER_VISITOR = 1000;   // per 24 hours; anything beyond is noise or abuse
    public const MAX_ENGAGED_MS = 4 * 3600 * 1000;

    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Db::module('analytics');
    }

    /** Visitor key for someone who accepted cookies: a hash of their visitor id cookie. */
    public static function consentedVisitor(string $visitorId): string
    {
        return substr(hash('sha256', 'vid:' . $visitorId), 0, 16);
    }

    /** Visitor key for someone without consent: changes every day. */
    public function visitorHash(string $ip, string $userAgent, string $day, int $now): string
    {
        return substr(hash_hmac('sha256', $ip . "\n" . $userAgent, $this->salt($day, $now)), 0, 16);
    }

    /**
     * Today's salt. The first request of a new day creates it, deletes every
     * older salt (which is what makes old hashes unlinkable), prunes old views
     * and clears IP addresses past their retention period.
     */
    public function salt(string $day, int $now): string
    {
        $find = $this->db->prepare('SELECT salt FROM salts WHERE day = ?');
        $find->execute([$day]);
        $salt = $find->fetchColumn();
        if (is_string($salt)) {
            return $salt;
        }

        $this->db->prepare('INSERT OR IGNORE INTO salts (day, salt) VALUES (?, ?)')->execute([$day, bin2hex(random_bytes(32))]);
        $this->db->prepare('DELETE FROM salts WHERE day <> ?')->execute([$day]);
        $prune = $this->db->prepare('DELETE FROM views WHERE ts < :before');
        $prune->bindValue(':before', $now - self::RETAIN_DAYS * 86400, PDO::PARAM_INT);
        $prune->execute();
        $clear = $this->db->prepare('UPDATE views SET ip = NULL, user_agent = NULL WHERE ip IS NOT NULL AND ts < :before');
        $clear->bindValue(':before', $now - self::IP_RETAIN_DAYS * 86400, PDO::PARAM_INT);
        $clear->execute();

        $find->execute([$day]); // another request may have won the race; use whichever salt was stored

        return (string) $find->fetchColumn();
    }

    /**
     * @param array{key: string, visitor: string, consent?: bool, ip?: ?string, user_agent?: ?string,
     *              day: string, hour: int, ts: int, path: string, title: string,
     *              referrer: string, channel: string, utm_source: string, utm_medium: string, utm_campaign: string,
     *              country: string, browser: string, os: string, device: string, screen: int, lang: string} $v
     *        ip and user_agent are stored only when consent is true.
     * @return bool false if the view was a duplicate or over the per-visitor cap
     */
    public function recordView(array $v): bool
    {
        $count = $this->db->prepare('SELECT COUNT(*) FROM views WHERE visitor = :visitor AND ts > :since');
        $count->bindValue(':visitor', $v['visitor']);
        $count->bindValue(':since', $v['ts'] - 86400, PDO::PARAM_INT);
        $count->execute();
        if ((int) $count->fetchColumn() >= self::MAX_VIEWS_PER_VISITOR) {
            return false;
        }

        $this->db->beginTransaction();
        try {
            // Same visit if this visitor's previous view was less than VISIT_GAP ago.
            $last = $this->db->prepare('SELECT visit_id, ts FROM views WHERE visitor = ? ORDER BY ts DESC, id DESC LIMIT 1');
            $last->execute([$v['visitor']]);
            $previous = $last->fetch();
            $visit = is_array($previous) && $v['ts'] - (int) $previous['ts'] <= self::VISIT_GAP ? (int) $previous['visit_id'] : null;

            $insert = $this->db->prepare(
                'INSERT OR IGNORE INTO views (view_key, visit_id, visitor, consent, day, hour, ts, updated_at, path, referrer, channel,
                    utm_source, utm_medium, utm_campaign, country, browser, os, device, screen, lang, ip, user_agent)
                 VALUES (:key, :visit, :visitor, :consent, :day, :hour, :ts, :ts, :path, :referrer, :channel,
                    :utm_source, :utm_medium, :utm_campaign, :country, :browser, :os, :device, :screen, :lang, :ip, :user_agent)'
            );
            foreach (['key', 'visitor', 'day', 'path', 'referrer', 'channel', 'utm_source', 'utm_medium', 'utm_campaign', 'country', 'browser', 'os', 'device', 'lang'] as $field) {
                $insert->bindValue(':' . $field, $v[$field]);
            }
            $insert->bindValue(':visit', $visit, $visit === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $insert->bindValue(':hour', $v['hour'], PDO::PARAM_INT);
            $insert->bindValue(':ts', $v['ts'], PDO::PARAM_INT);
            $insert->bindValue(':screen', $v['screen'], PDO::PARAM_INT);
            $consent = (bool) ($v['consent'] ?? false);
            $insert->bindValue(':consent', $consent ? 1 : 0, PDO::PARAM_INT);
            $insert->bindValue(':ip', $consent ? ($v['ip'] ?? null) : null);
            $insert->bindValue(':user_agent', $consent ? ($v['user_agent'] ?? null) : null);
            $insert->execute();

            if ($insert->rowCount() === 0) { // the same beacon twice
                $this->db->commit();
                return false;
            }
            if ($visit === null) {
                $id = (int) $this->db->lastInsertId();
                $start = $this->db->prepare('UPDATE views SET visit_id = :id WHERE id = :id');
                $start->bindValue(':id', $id, PDO::PARAM_INT);
                $start->execute();
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        if ($v['title'] !== '') {
            $title = $this->db->prepare(
                'INSERT INTO titles (path, title, updated_at) VALUES (:path, :title, :ts)
                 ON CONFLICT (path) DO UPDATE SET title = excluded.title, updated_at = excluded.updated_at'
            );
            $title->bindValue(':path', $v['path']);
            $title->bindValue(':title', $v['title']);
            $title->bindValue(':ts', $v['ts'], PDO::PARAM_INT);
            $title->execute();
        }

        return true;
    }

    /**
     * Someone just accepted cookies: today's views under their anonymous daily
     * hash become theirs, so the page they accepted on (often their only page)
     * and the rest of the visit count as one consented visitor, not two people.
     */
    public function adopt(string $anonymousHash, string $visitor, string $day, string $ip, string $userAgent): void
    {
        $update = $this->db->prepare(
            'UPDATE views SET visitor = :visitor, consent = 1, ip = :ip, user_agent = :ua
             WHERE visitor = :anonymous AND day = :day AND consent = 0'
        );
        $update->execute([':visitor' => $visitor, ':ip' => $ip, ':ua' => $userAgent, ':anonymous' => $anonymousHash, ':day' => $day]);
    }

    /**
     * Time on page and scroll depth, sent when the visitor leaves or hides the
     * tab (possibly several times; totals only ever go up). The view key is a
     * 96-bit random value only that browser knows.
     */
    public function recordLeave(string $key, int $engagedMs, int $scroll, int $now): void
    {
        $update = $this->db->prepare(
            'UPDATE views SET engaged_ms = MAX(engaged_ms, :engaged), scroll = MAX(scroll, :scroll), updated_at = :now
             WHERE view_key = :key AND ts >= :since'
        );
        $update->bindValue(':engaged', max(0, min($engagedMs, self::MAX_ENGAGED_MS)), PDO::PARAM_INT);
        $update->bindValue(':scroll', max(0, min($scroll, 100)), PDO::PARAM_INT);
        $update->bindValue(':now', $now, PDO::PARAM_INT);
        $update->bindValue(':since', $now - 86400, PDO::PARAM_INT);
        $update->bindValue(':key', $key);
        $update->execute();
    }
}
