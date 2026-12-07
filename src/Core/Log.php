<?php

declare(strict_types=1);

namespace Core;

/** Appends timestamped lines to storage/logs/<channel>.log. */
final class Log
{
    public static function error(string $message, string $channel = 'app'): void
    {
        self::write('ERROR', $message, $channel);
    }

    public static function info(string $message, string $channel = 'app'): void
    {
        self::write('INFO', $message, $channel);
    }

    private static function write(string $level, string $message, string $channel): void
    {
        $channel = preg_replace('/[^a-z0-9_-]/i', '', $channel) ?: 'app';
        $line = sprintf("[%s] %s: %s\n", date('Y-m-d H:i:s'), $level, $message);

        $file = LOG_ROOT . '/' . $channel . '.log';
        $isNew = !is_file($file);
        @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);

        // A CLI script run as root (create-admin.php) would otherwise leave a
        // log the web server can never append to. Hand it to the folder's owner.
        if ($isNew && function_exists('posix_geteuid') && posix_geteuid() === 0 && is_file($file)) {
            $owner = @fileowner(LOG_ROOT);
            $group = @filegroup(LOG_ROOT);
            if ($owner !== false && $group !== false) {
                @chown($file, $owner);
                @chgrp($file, $group);
            }
        }
    }
}
