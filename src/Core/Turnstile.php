<?php

declare(strict_types=1);

namespace Core;

/**
 * Cloudflare Turnstile ("I'm not a robot") server-side check. Fails closed.
 * Load and render the widget in the browser with site.turnstile (core/site.js).
 */
final class Turnstile
{
    /** Session key holding the hash of the last token sent to siteverify. */
    private const LAST_TOKEN = 'turnstile_last';

    private const USED_MESSAGE = 'That robot check has expired or was already used. Please try again.';

    /** @throws HttpException when the token is missing, invalid, or the check can't run */
    public static function verify(string $token, string $channel = 'app'): void
    {
        $secret = (string) getenv('TURNSTILE_SECRET_KEY');
        if ($secret === '') {
            Log::error('TURNSTILE_SECRET_KEY is not set.', $channel);
            throw new HttpException(503, 'This form is not available right now.');
        }
        if ($token === '' || strlen($token) > 2048) {
            throw new HttpException(422, 'Please complete the "I\'m not a robot" check.');
        }

        // A token is good for one siteverify call. A form sent twice (double
        // submit, a resend from the back button) carries the same token again:
        // refuse it here instead of making a second call that Cloudflare would
        // reject as a duplicate. Sessions lock per request, so a duplicate sent
        // at the same moment waits for the first and then sees its hash.
        $hash = hash('sha256', $token);
        if (isset($_SESSION) && ($_SESSION[self::LAST_TOKEN] ?? null) === $hash) {
            Log::info('Turnstile token reused; not sent to siteverify again.', $channel);
            throw new HttpException(422, self::USED_MESSAGE);
        }

        $post = http_build_query([
            'secret' => $secret,
            'response' => $token,
            'remoteip' => $_SERVER['REMOTE_ADDR'] ?? '',
        ]);
        $url = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

        $raw = false;
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $post,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 10,
            ]);
            $raw = curl_exec($ch);
            curl_close($ch);
        } else {
            $raw = @file_get_contents($url, false, stream_context_create(['http' => [
                'method' => 'POST',
                'header' => 'Content-Type: application/x-www-form-urlencoded',
                'content' => $post,
                'timeout' => 10,
            ]]));
        }

        $result = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($result)) {
            // Cloudflare never answered, so the token wasn't used and may be sent again.
            Log::error('Turnstile verification request failed.', $channel);
            throw new HttpException(502, 'Could not verify the robot check. Please try again.');
        }
        if (isset($_SESSION)) {
            $_SESSION[self::LAST_TOKEN] = $hash;
        }
        if (empty($result['success'])) {
            $codes = array_map(
                static fn ($code): string => preg_replace('/[^a-z0-9-]/i', '', (string) $code),
                array_filter((array) ($result['error-codes'] ?? []), 'is_scalar'),
            );
            Log::info('Turnstile check failed: ' . ($codes !== [] ? implode(', ', $codes) : 'no error code'), $channel);
            if (in_array('timeout-or-duplicate', $codes, true)) {
                throw new HttpException(422, self::USED_MESSAGE);
            }
            throw new HttpException(422, 'The robot check failed. Please try again.');
        }
    }
}
