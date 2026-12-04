<?php

declare(strict_types=1);

namespace Core;

/** Cloudflare Turnstile ("I'm not a robot") server-side check. Fails closed. */
final class Turnstile
{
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
            Log::error('Turnstile verification request failed.', $channel);
            throw new HttpException(502, 'Could not verify the robot check. Please try again.');
        }
        if (empty($result['success'])) {
            throw new HttpException(422, 'The robot check failed. Please try again.');
        }
    }
}
