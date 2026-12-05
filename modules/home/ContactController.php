<?php

declare(strict_types=1);

namespace Modules\Home;

use Core\HttpException;
use Core\Log;
use Core\Mailer;
use Core\Request;
use Core\Response;
use Core\Turnstile;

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

        // Every check that can refuse the message without the robot check runs
        // before it, and says the token is still unused, so a refused request
        // spends no Turnstile token (or siteverify call) and contact.js lets the
        // visitor fix the form and resend without solving the check again.
        $refuse = static fn (int $status, string $text): HttpException => new HttpException($status, $text, ['captcha' => 'unused']);

        if ($name === '' || mb_strlen($name) > 100) {
            throw $refuse(422, 'Please enter your name (100 characters max).');
        }
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || mb_strlen($email) > 200) {
            throw $refuse(422, 'Please enter a valid email address.');
        }
        if (mb_strlen($phone) > 50) {
            throw $refuse(422, 'Phone number is too long.');
        }
        if ($message === '' || mb_strlen($message) > 5000) {
            throw $refuse(422, 'Please enter a message (5000 characters max).');
        }

        // Simple per-session throttle.
        $now = time();
        $recent = array_filter(
            $_SESSION['contact_sent'] ?? [],
            static fn (int $t): bool => $t > $now - 3600,
        );
        if (count($recent) >= self::MAX_PER_HOUR) {
            throw $refuse(429, 'Too many messages. Please try again later.');
        }

        if (!Mailer::isConfigured()) {
            Log::error('Contact form: SMTP_HOST, SMTP_USERNAME and SMTP_PASSWORD must be set.', 'contact');
            throw $refuse(503, 'Contact form is not available right now.');
        }

        Turnstile::verify($field('turnstile'), 'contact');

        $to = (string) (getenv('MAIL_TO') ?: Mailer::from());
        $body = "Name: $name\nEmail: $email\n"
            . ($phone !== '' ? "Phone: $phone\n" : '')
            . "\n$message\n";

        try {
            Mailer::send($to, 'Website contact: ' . $name, $body, $email);
        } catch (\Throwable $e) {
            Log::error('Contact form send failed: ' . $e->getMessage(), 'contact');
            throw new HttpException(502, 'Sorry, your message could not be sent. Please try again later.');
        }

        $recent[] = $now;
        $_SESSION['contact_sent'] = array_values($recent);

        return Response::json(['ok' => true]);
    }
}
