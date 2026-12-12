<?php

declare(strict_types=1);

namespace Modules\Donate;

use Core\HttpException;
use Core\Log;

/**
 * A minimal Stripe REST client (no SDK: the site has no Composer). Requests are
 * form-encoded with the secret key from STRIPE_SECRET_KEY, which is never logged.
 * The HTTP transport is injectable so tests never reach Stripe.
 */
final class StripeApi
{
    private const BASE = 'https://api.stripe.com';

    /** @var callable(string, string, string, array<int, string>): array{0: int, 1: string} */
    private $transport;

    /**
     * @param (callable(string, string, string, array<int, string>): array{0: int, 1: string})|null $transport
     *        (method, url, body, headers) => [status, responseBody]
     */
    public function __construct(private readonly string $secretKey, ?callable $transport = null)
    {
        $this->transport = $transport ?? self::curl(...);
    }

    public static function fromEnv(): self
    {
        $key = (string) getenv('STRIPE_SECRET_KEY');
        if ($key === '') {
            Log::error('STRIPE_SECRET_KEY is not set.', 'donate');
            throw new HttpException(503, 'Donations are not available right now.');
        }

        return new self($key);
    }

    /**
     * @param array<string, mixed> $params nested arrays become bracket keys
     * @return array<string, mixed>
     */
    public function post(string $path, array $params, ?string $idempotencyKey = null): array
    {
        $headers = $idempotencyKey !== null ? ['Idempotency-Key: ' . $idempotencyKey] : [];

        return $this->request('POST', $path, self::encode($params), $headers);
    }

    /** @return array<string, mixed> */
    public function get(string $path): array
    {
        return $this->request('GET', $path, '', []);
    }

    /**
     * Stripe's form encoding: a[b][0][c]=v.
     *
     * @param array<string, mixed> $params
     */
    public static function encode(array $params): string
    {
        $pairs = [];
        $walk = static function (mixed $value, string $prefix) use (&$walk, &$pairs): void {
            if (is_array($value)) {
                foreach ($value as $k => $v) {
                    $walk($v, $prefix === '' ? (string) $k : $prefix . '[' . $k . ']');
                }

                return;
            }
            if (is_bool($value)) {
                $value = $value ? 'true' : 'false';
            }
            $pairs[] = rawurlencode($prefix) . '=' . rawurlencode((string) $value);
        };
        $walk($params, '');

        return implode('&', $pairs);
    }

    /**
     * @param array<int, string> $headers
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, string $body, array $headers): array
    {
        if (!preg_match('#^/v1/[a-z0-9_/]+$#i', $path)) {
            throw new \InvalidArgumentException('Invalid Stripe path.');
        }

        $headers[] = 'Authorization: Bearer ' . $this->secretKey;
        if ($method === 'POST') {
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        }

        try {
            [$status, $raw] = ($this->transport)($method, self::BASE . $path, $body, $headers);
        } catch (\Throwable $e) {
            Log::error('Stripe request failed: ' . $e->getMessage(), 'donate');
            throw new StripeUnavailable('Stripe could not be reached.', 0, $e);
        }

        $data = json_decode($raw, true);
        if (!is_array($data)) {
            Log::error("Stripe sent a non-JSON reply (HTTP $status).", 'donate');
            throw new StripeUnavailable('Stripe sent an unreadable reply.');
        }
        if ($status >= 400) {
            $error = is_array($data['error'] ?? null) ? $data['error'] : [];
            Log::error(sprintf('Stripe %s %s -> %d %s: %s', $method, $path, $status, (string) ($error['type'] ?? ''), (string) ($error['message'] ?? '')), 'donate');
            // 5xx and 429 are worth retrying with the same idempotency key; the rest are our mistake.
            if ($status >= 500 || $status === 429) {
                throw new StripeUnavailable('Stripe is busy.');
            }
            throw new \RuntimeException('Stripe refused the request.');
        }

        return $data;
    }

    /** @param array<int, string> $headers */
    private static function curl(string $method, string $url, string $body, array $headers): array
    {
        if (!function_exists('curl_init')) {
            throw new \RuntimeException('The PHP curl extension is required.');
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 20,
        ]);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        if ($raw === false) {
            throw new \RuntimeException($error !== '' ? $error : 'curl failed');
        }

        return [$status, (string) $raw];
    }
}
