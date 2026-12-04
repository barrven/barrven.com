<?php

declare(strict_types=1);

namespace Modules\Home;

use Core\HttpException;
use Core\Log;
use Core\Request;
use Core\Response;

final class ContactController
{
    private const MAX_PER_HOUR = 5;

    public static function send(): Response
    {
        $data = Request::json();
        $field = static fn (string $key): string => is_string($data[$key] ?? null) ? trim($data[$key]) : '';

        // Honeypot: real visitors never fill this hidden field.
        if ($field('website') !== '') {
            return Response::json(['ok' => true]);
        }

        $name = $field('name');
        $email = $field('email');
        $phone = $field('phone');
        $message = $field('message');

        if ($name === '' || mb_strlen($name) > 100) {
            throw new HttpException(422, 'Please enter your name (100 characters max).');
        }
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || mb_strlen($email) > 200) {
            throw new HttpException(422, 'Please enter a valid email address.');
        }
        if (mb_strlen($phone) > 50) {
            throw new HttpException(422, 'Phone number is too long.');
        }
        if ($message === '' || mb_strlen($message) > 5000) {
            throw new HttpException(422, 'Please enter a message (5000 characters max).');
        }

        self::verifyCaptcha($field('turnstile'));

        // Simple per-session throttle.
        $now = time();
        $recent = array_filter(
            $_SESSION['contact_sent'] ?? [],
            static fn (int $t): bool => $t > $now - 3600,
        );
        if (count($recent) >= self::MAX_PER_HOUR) {
            throw new HttpException(429, 'Too many messages. Please try again later.');
        }

        $host = (string) getenv('SMTP_HOST');
        $user = (string) getenv('SMTP_USERNAME');
        $pass = (string) getenv('SMTP_PASSWORD');
        $from = (string) (getenv('MAIL_FROM') ?: 'info@barrven.com');
        $to = (string) (getenv('MAIL_TO') ?: $from);

        if ($host === '' || $user === '' || $pass === '' || $from === '' || $to === '') {
            Log::error('Contact form: SMTP_HOST, SMTP_USERNAME and SMTP_PASSWORD must be set.', 'contact');
            throw new HttpException(503, 'Contact form is not available right now.');
        }

        $body = "Name: $name\nEmail: $email\n"
            . ($phone !== '' ? "Phone: $phone\n" : '')
            . "\n$message\n";

        try {
            (new SmtpMailer($host, (int) (getenv('SMTP_PORT') ?: 587), $user, $pass))
                ->send($from, $to, 'Website contact: ' . $name, $body, $email);
        } catch (\Throwable $e) {
            Log::error('Contact form send failed: ' . $e->getMessage(), 'contact');
            throw new HttpException(502, 'Sorry, your message could not be sent. Please try again later.');
        }

        $recent[] = $now;
        $_SESSION['contact_sent'] = array_values($recent);

        return Response::json(['ok' => true]);
    }

    /** Verifies a Cloudflare Turnstile token; fails closed if unconfigured or unreachable. */
    private static function verifyCaptcha(string $token): void
    {
        $secret = (string) getenv('TURNSTILE_SECRET_KEY');
        if ($secret === '') {
            Log::error('Contact form: TURNSTILE_SECRET_KEY is not set.', 'contact');
            throw new HttpException(503, 'Contact form is not available right now.');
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
            Log::error('Contact form: Turnstile verification request failed.', 'contact');
            throw new HttpException(502, 'Could not verify the robot check. Please try again.');
        }
        if (empty($result['success'])) {
            throw new HttpException(422, 'The robot check failed. Please try again.');
        }
    }
}
