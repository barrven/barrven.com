<?php

declare(strict_types=1);

namespace Modules\Home;

/**
 * Minimal SMTP client (STARTTLS on 587, or implicit TLS on 465) for sending a
 * single plain-text message. Enough for Amazon SES SMTP; no dependencies.
 */
final class SmtpMailer
{
    /** @var resource|null */
    private $socket = null;

    public function __construct(
        private readonly string $host,
        private readonly int $port,
        private readonly string $username,
        private readonly string $password,
    ) {
    }

    public function send(string $from, string $to, string $subject, string $body, ?string $replyTo = null): void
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
