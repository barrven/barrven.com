<?php

declare(strict_types=1);

namespace Modules\Feedback;

/**
 * Screenshots and logs are deleted RETAIN_DAYS after they were sent. The
 * written feedback stays until you delete it in the admin portal. Runs at
 * most once a day, triggered by the next submission, so no cron job is needed.
 */
final class Retention
{
    public const RETAIN_DAYS = 90;
    private const INTERVAL = 86400;

    /** @return int number of attachments deleted (0 when it already ran today) */
    public static function run(Store $store, string $uploadDir, ?int $now = null): int
    {
        $now ??= time();
        $last = (int) $store->meta('last_purge');
        if ($last > $now - self::INTERVAL) {
            return 0;
        }
        $store->setMeta('last_purge', (string) $now);

        $names = $store->purgeAttachments($now - self::RETAIN_DAYS * 86400);
        foreach ($names as $name) {
            if (preg_match('/^[a-f0-9]{32}\.[a-z]{3,4}$/', $name)) {
                @unlink($uploadDir . '/' . $name);
            }
        }

        return count($names);
    }
}
