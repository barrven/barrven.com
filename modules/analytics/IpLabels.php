<?php

declare(strict_types=1);

namespace Modules\Analytics;

use Core\Db;
use PDO;

/**
 * The owner's labels for IP addresses ("Home", "Work laptop") and the ones left
 * out of the stats. Set at /admin/ips (Modules\Admin\IpLabelsController).
 *
 * Excluding an IP stops its new views being recorded at all (Collector), which
 * covers visitors without cookies too, whose IP is never stored. Views already
 * stored with that IP (visitors who accepted cookies) stay in the database but
 * are left out of every report (the counted_views view), so un-excluding brings
 * them back; views that arrived while it was excluded were never kept.
 */
final class IpLabels
{
    public const MAX_LABEL = 60;

    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Db::module('analytics');
    }

    /** The canonical form of an IPv4 or IPv6 address, or null if it isn't one. */
    public static function normalize(string $ip): ?string
    {
        $ip = trim($ip);
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return null;
        }
        $packed = inet_pton($ip);

        return $packed === false ? null : (inet_ntop($packed) ?: null);
    }

    /** A label without control characters, capped at MAX_LABEL. */
    public static function cleanLabel(string $label): string
    {
        $label = preg_replace('/[\x00-\x1f\x7f]+/u', ' ', $label) ?? '';

        return trim(mb_substr(trim($label), 0, self::MAX_LABEL));
    }

    /**
     * Every labelled or excluded IP, labelled ones first by label, with how many
     * stored views carry it.
     *
     * @return list<array{ip: string, label: string, excluded: bool, updated_at: int, views: int, last_seen: ?int}>
     */
    public function all(): array
    {
        $rows = $this->db->query(
            "SELECT l.ip, l.label, l.excluded, l.updated_at,
                    (SELECT COUNT(*) FROM views v WHERE v.ip = l.ip) AS views,
                    (SELECT MAX(ts) FROM views v WHERE v.ip = l.ip) AS last_seen
             FROM ip_labels l ORDER BY l.label = '', l.label COLLATE NOCASE, l.ip"
        )->fetchAll(PDO::FETCH_ASSOC);

        return array_map(static fn (array $r): array => [
            'ip' => (string) $r['ip'],
            'label' => (string) $r['label'],
            'excluded' => (int) $r['excluded'] === 1,
            'updated_at' => (int) $r['updated_at'],
            'views' => (int) $r['views'],
            'last_seen' => $r['last_seen'] === null ? null : (int) $r['last_seen'],
        ], $rows);
    }

    /** @return array{ip: string, label: string, excluded: bool}|null */
    public function find(string $ip): ?array
    {
        $ip = self::normalize($ip);
        if ($ip === null) {
            return null;
        }
        $query = $this->db->prepare('SELECT ip, label, excluded FROM ip_labels WHERE ip = ?');
        $query->execute([$ip]);
        $row = $query->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? ['ip' => (string) $row['ip'], 'label' => (string) $row['label'], 'excluded' => (int) $row['excluded'] === 1] : null;
    }

    public function isExcluded(string $ip): bool
    {
        return $this->find($ip)['excluded'] ?? false;
    }

    /**
     * Sets an IP's label and exclusion. With no label and no exclusion there is
     * nothing to keep, so the row is removed.
     *
     * @throws \InvalidArgumentException when $ip isn't an IP address
     */
    public function save(string $ip, string $label, bool $excluded, int $now): void
    {
        $canonical = self::normalize($ip);
        if ($canonical === null) {
            throw new \InvalidArgumentException('Not an IP address.');
        }
        $label = self::cleanLabel($label);
        if ($label === '' && !$excluded) {
            $this->delete($canonical);
            return;
        }

        $query = $this->db->prepare(
            'INSERT INTO ip_labels (ip, label, excluded, updated_at) VALUES (:ip, :label, :excluded, :now)
             ON CONFLICT (ip) DO UPDATE SET label = excluded.label, excluded = excluded.excluded, updated_at = excluded.updated_at'
        );
        $query->bindValue(':ip', $canonical);
        $query->bindValue(':label', $label);
        $query->bindValue(':excluded', $excluded ? 1 : 0, PDO::PARAM_INT);
        $query->bindValue(':now', $now, PDO::PARAM_INT);
        $query->execute();
    }

    /** @return bool false if the IP had no label */
    public function delete(string $ip): bool
    {
        $ip = self::normalize($ip);
        if ($ip === null) {
            return false;
        }
        $query = $this->db->prepare('DELETE FROM ip_labels WHERE ip = ?');
        $query->execute([$ip]);

        return $query->rowCount() > 0;
    }
}
