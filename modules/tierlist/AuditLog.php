<?php

declare(strict_types=1);

namespace Modules\Tierlist;

use Core\ClientIp;
use Core\Log;

/** Writes storage/logs/tierlist.log lines with the source IP appended. */
final class AuditLog
{
    public static function info(string $message): void
    {
        $ip = ClientIp::resolve($_SERVER);
        Log::info($message . ' [ip ' . self::clean($ip) . ']', 'tierlist');
    }

    /** Strips control characters so user input can't forge log lines. */
    public static function clean(string $value): string
    {
        return preg_replace('/[\x00-\x1f\x7f]+/', ' ', $value) ?? '';
    }
}
