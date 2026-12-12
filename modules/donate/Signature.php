<?php

declare(strict_types=1);

namespace Modules\Donate;

/**
 * Verifies Stripe's "Stripe-Signature" header: "t=<unix>,v1=<hex hmac>[,v1=...]",
 * where the HMAC-SHA256 is over "<t>.<raw body>" with the endpoint's signing secret.
 */
final class Signature
{
    /** Seconds a signed timestamp may differ from now (Stripe's default). */
    public const TOLERANCE = 300;

    public static function valid(string $payload, string $header, string $secret, ?int $now = null): bool
    {
        if ($secret === '' || $header === '') {
            return false;
        }

        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $header) as $part) {
            [$k, $v] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($k === 't' && ctype_digit($v)) {
                $timestamp = (int) $v;
            } elseif ($k === 'v1' && $v !== '') {
                $signatures[] = $v;
            }
        }
        if ($timestamp === null || $signatures === []) {
            return false;
        }
        if (abs(($now ?? time()) - $timestamp) > self::TOLERANCE) {
            return false;
        }

        $expected = hash_hmac('sha256', $timestamp . '.' . $payload, $secret);
        foreach ($signatures as $signature) {
            if (hash_equals($expected, $signature)) {
                return true;
            }
        }

        return false;
    }
}
