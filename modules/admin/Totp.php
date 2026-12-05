<?php

declare(strict_types=1);

namespace Modules\Admin;

/** RFC 6238 time-based one-time passwords (SHA-1, 6 digits, 30 s), as used by authenticator apps. */
final class Totp
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    public const PERIOD = 30;

    public static function generateSecret(): string
    {
        return self::base32Encode(random_bytes(20));
    }

    public static function base32Encode(string $binary): string
    {
        $bits = '';
        foreach (str_split($binary) as $char) {
            $bits .= str_pad(decbin(ord($char)), 8, '0', STR_PAD_LEFT);
        }

        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= self::ALPHABET[bindec(str_pad($chunk, 5, '0'))];
        }

        return $out;
    }

    /** @return string|null null if the text isn't valid base32 */
    public static function base32Decode(string $text): ?string
    {
        $text = strtoupper(preg_replace('/[\s=-]+/', '', $text) ?? '');
        if ($text === '') {
            return null;
        }

        $bits = '';
        foreach (str_split($text) as $char) {
            $index = strpos(self::ALPHABET, $char);
            if ($index === false) {
                return null;
            }
            $bits .= str_pad(decbin($index), 5, '0', STR_PAD_LEFT);
        }

        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $out .= chr((int) bindec($byte));
            }
        }

        return $out;
    }

    /** The 6-digit code for one 30-second step. */
    public static function code(string $secret, int $step): string
    {
        $key = self::base32Decode($secret);
        if ($key === null) {
            throw new \InvalidArgumentException('Invalid TOTP secret');
        }

        $hash = hash_hmac('sha1', pack('J', $step), $key, true);
        $offset = ord($hash[19]) & 0x0f;
        $number = ((ord($hash[$offset]) & 0x7f) << 24)
            | (ord($hash[$offset + 1]) << 16)
            | (ord($hash[$offset + 2]) << 8)
            | ord($hash[$offset + 3]);

        return str_pad((string) ($number % 1000000), 6, '0', STR_PAD_LEFT);
    }

    /**
     * Check a code, allowing one step of clock drift either way. Only steps
     * newer than $lastStep count, so a code can never be used twice.
     *
     * @return int|null the matched step (store it as the new $lastStep), or null
     */
    public static function verify(string $secret, string $input, int $lastStep, ?int $now = null): ?int
    {
        $input = preg_replace('/\s+/', '', $input) ?? '';
        if (!preg_match('/^\d{6}$/', $input)) {
            return null;
        }

        $current = intdiv($now ?? time(), self::PERIOD);
        $matched = null;

        for ($drift = -1; $drift <= 1; $drift++) {
            $step = $current + $drift;
            if ($step > $lastStep && hash_equals(self::code($secret, $step), $input)) {
                $matched = $step;
            }
        }

        return $matched;
    }

    /** otpauth:// URI that authenticator apps (and QR generators) understand. */
    public static function uri(string $secret, string $account, string $issuer): string
    {
        return 'otpauth://totp/' . rawurlencode($issuer . ':' . $account)
            . '?secret=' . $secret . '&issuer=' . rawurlencode($issuer);
    }
}
