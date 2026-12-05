<?php

declare(strict_types=1);

namespace Modules\Admin;

use Core\Log;

/** Records admin events in the admin_audit table and in storage/logs/admin.log. */
final class Audit
{
    public static function record(string $action, ?int $adminId = null, string $username = '', string $target = ''): void
    {
        $ip = self::clean((string) ($_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? '?'));
        $username = self::clean($username);
        $target = self::clean($target);

        try {
            (new Store())->audit($action, $adminId, $username, $target, $ip);
        } catch (\Throwable $e) {
            Log::error('Audit write failed: ' . $e->getMessage(), 'admin');
        }

        Log::info("$action user='$username' target='$target' [ip $ip]", 'admin');
    }

    /** Strips control characters (and caps length) so input can't forge log lines. */
    public static function clean(string $value): string
    {
        return mb_substr(preg_replace('/[\x00-\x1f\x7f]+/', ' ', $value) ?? '', 0, 200);
    }
}
