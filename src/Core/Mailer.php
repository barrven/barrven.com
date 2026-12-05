<?php

declare(strict_types=1);

namespace Core;

/**
 * The one place the site sends email. A minimal SMTP client (STARTTLS on 587,
 * or implicit TLS on 465) for a single plain-text message; enough for Amazon
 * SES SMTP, no dependencies.
 *
 * Settings come from .env: SMTP_HOST, SMTP_PORT (default 587), SMTP_USERNAME,
 * SMTP_PASSWORD and MAIL_FROM (default info@barrven.com).
 */
final class Mailer
{
    private const DEFAULT_PORT = 587;
    private const DEFAULT_FROM = 'info@barrven.com';

    /** @var resource|null */
    private $socket = null;

    private function __construct(
        private readonly string $host,
        private readonly int $port,
        private readonly string $username,
        private readonly string $password,
    ) {
    }

    /** True when SMTP_HOST, SMTP_USERNAME and SMTP_PASSWORD are all set. */
    public static function isConfigured(): bool
    {
        return (string) getenv('SMTP_HOST') !== ''
            && (string) getenv('SMTP_USERNAME') !== ''
            && (string) getenv('SMTP_PASSWORD') !== '';
    }

    /** The sender address: MAIL_FROM, or info@barrven.com. */
    public static function from(): string
    {
        return (string) (getenv('MAIL_FROM') ?: self::DEFAULT_FROM);
    }

    /**
     * Sends one plain-text email from MAIL_FROM.
     *
     * @throws \RuntimeException when SMTP isn't configured or the server rejects the message
     * @throws \InvalidArgumentException when an address is invalid
     */
    public static function send(string $to, string $subject, string $body, ?string $replyTo = null): void
    {
        if (!self::isConfigured()) {
            throw new \RuntimeException('SMTP_HOST, SMTP_USERNAME and SMTP_PASSWORD must be set.');
        }

        (new self(
            (string) getenv('SMTP_HOST'),
            (int) (getenv('SMTP_PORT') ?: self::DEFAULT_PORT),
            (string) getenv('SMTP_USERNAME'),
            (string) getenv('SMTP_PASSWORD'),
        ))->deliver(self::from(), $to, $subject, $body, $replyTo);
    }

    private function deliver(string $from, string $to, string $subject, string $body, ?string $replyTo): void
    {
        $implicit = $this->port === 465;
        $this->socket = @stream_socket_client(
            ($implicit ? 'ssl://' : 'tcp://') . $this->host . ':' . $this->port,
            $errno,
            $errstr,
            10,
        );
        if (!is_resource($this->socket)) {
            throw new \RuntimeException("SMTP connect failed: $errstr ($errno)");
        }
        stream_set_timeout($this->socket, 15);

        try {
            $this->expect(220);
            $this->command('EHLO barrven.com', 250);

            if (!$implicit) {
                $this->command('STARTTLS', 220);
                if (!stream_socket_enable_crypto($this->socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                    throw new \RuntimeException('SMTP STARTTLS failed');
                }
                $this->command('EHLO barrven.com', 250);
            }

            $this->command('AUTH LOGIN', 334);
            $this->command(base64_encode($this->username), 334);
            $this->command(base64_encode($this->password), 235);

            $this->command('MAIL FROM:<' . $this->address($from) . '>', 250);
            $this->command('RCPT TO:<' . $this->address($to) . '>', [250, 251]);
            $this->command('DATA', 354);

            $headers = [
                'Date: ' . date('r'),
                'From: ' . $this->address($from),
                'To: ' . $this->address($to),
                'Subject: =?UTF-8?B?' . base64_encode($this->line($subject)) . '?=',
                'MIME-Version: 1.0',
                'Content-Type: text/plain; charset=UTF-8',
                'Content-Transfer-Encoding: base64',
            ];
            if ($replyTo !== null) {
                array_splice($headers, 3, 0, 'Reply-To: ' . $this->address($replyTo));
            }

            $message = implode("\r\n", $headers) . "\r\n\r\n"
                . chunk_split(base64_encode($body), 76, "\r\n");

            // Base64 output contains no leading dots, so no dot-stuffing needed.
            $this->command($message . '.', 250);
            $this->command('QUIT', 221);
        } finally {
            if (is_resource($this->socket)) {
                fclose($this->socket);
            }
        }
    }

    /** Strips anything that could inject headers or SMTP commands. */
    private function line(string $value): string
    {
        return trim(str_replace(["\r", "\n", "\0"], ' ', $value));
    }

    private function address(string $value): string
    {
        $value = $this->line($value);
        if (filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
            throw new \InvalidArgumentException('Invalid email address');
        }

        return $value;
    }

    /** @param int|int[] $codes */
    private function command(string $line, int|array $codes): void
    {
        fwrite($this->socket, $line . "\r\n");
        $this->expect($codes);
    }

    /** @param int|int[] $codes */
    private function expect(int|array $codes): void
    {
        $codes = (array) $codes;
        $reply = '';

        while (($line = fgets($this->socket, 1024)) !== false) {
            $reply .= $line;
            // Multi-line replies use "250-"; the last line uses "250 ".
            if (strlen($line) >= 4 && $line[3] === ' ') {
                break;
            }
        }

        if (!in_array((int) substr($reply, 0, 3), $codes, true)) {
            throw new \RuntimeException('SMTP error: ' . trim($reply));
        }
    }
}
