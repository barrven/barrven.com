<?php

declare(strict_types=1);

namespace Modules\Account;

/** The 6-digit code emailed at sign-up to prove the address belongs to the person signing up. */
final class SignupCode
{
    public const LENGTH = 6;

    public static function generate(): string
    {
        return str_pad((string) random_int(0, 10 ** self::LENGTH - 1), self::LENGTH, '0', STR_PAD_LEFT);
    }

    /** What was typed or pasted, digits only ("123 456" and " 123456\n" both work); null if it isn't a code. */
    public static function normalize(string $input): ?string
    {
        $digits = preg_replace('/\D+/', '', $input) ?? '';

        return strlen($digits) === self::LENGTH ? $digits : null;
    }

    public static function hash(string $code): string
    {
        return hash('sha256', $code);
    }

    public static function matches(string $code, string $storedHash): bool
    {
        return hash_equals($storedHash, self::hash($code));
    }
}
