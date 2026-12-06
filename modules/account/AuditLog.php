<?php

declare(strict_types=1);

namespace Modules\Account;

use Core\ClientIp;
use Core\Log;

/** Writes storage/logs/account.log lines with the visitor's IP appended. */
final class AuditLog
{
    public static function info(string $message): void
    {
        Log::info($message . ' [ip ' . self::clean(ClientIp::resolve($_SERVER)) . ']', 'account');
    }

    /** Strips control characters so user input can't forge log lines. */
    public static function clean(string $value): string
    {
        return preg_replace('/[\x00-\x1f\x7f]+/', ' ', $value) ?? '';
    }
}
