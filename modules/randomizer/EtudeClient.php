<?php

declare(strict_types=1);

namespace Modules\Randomizer;

/**
 * Asks Claude (Anthropic Messages API) to write an etude, and returns its reply text. Plain curl, like the quiz's
 * client, because the site uses no Composer packages. The key, model and timeout come from the controller
 * (ETUDE_API_KEY, ETUDE_MODEL); the key never leaves the server.
 *
 * Effort is "low": the etude has to come back within Cloudflare's 100 second limit for a request, and a short
 * study needs little deliberation. A refusal is retried by the API on another model where that is supported
 * (server-side fallbacks).
 */
final class EtudeClient
{
    public const DEFAULT_MODEL = 'claude-opus-5-5';
    private const URL = 'https://api.anthropic.com/v1/messages';
    private const VERSION = '2023-06-01';
    private const FALLBACK_BETA = 'server-side-fallback-2026-07-01';
    /** Models that take `fallbacks: "default"`. */
    private const FALLBACK_MODELS = ['claude-opus-5-5', 'claude-opus-5', 'claude-sonnet-5-5', 'claude-fable-5-1', 'claude-fable-5-2'];
    private const MAX_TOKENS = 16000;
    /** Seconds to wait for the reply: below Cloudflare's 100 s, so the page gets our error rather than a 524. */
    public const TIMEOUT = 85;

    /** @var \Closure(string, list<string>, array<string,mixed>): array{status:int, body:?string}|null */
    private ?\Closure $transport;

    /** @var \Closure(string): void|null */
    private ?\Closure $logger;

    /**
     * @param \Closure|null $transport replaces the HTTP call (tests): fn(url, headers, payload): {status, body}
     * @param \Closure|null $logger receives one line per failure (never the key)
     */
    public function __construct(
        private readonly string $apiKey,
        private readonly string $model = self::DEFAULT_MODEL,
        ?\Closure $transport = null,
        ?\Closure $logger = null,
        private readonly int $timeout = self::TIMEOUT,
    ) {
        $this->transport = $transport;
        $this->logger = $logger;
    }

    /** @throws EtudeException */
    public function write(string $system, string $user): string
    {
        $payload = [
            'model' => $this->model,
            'max_tokens' => self::MAX_TOKENS,
            'system' => $system,
            'messages' => [['role' => 'user', 'content' => $user]],
            'output_config' => ['effort' => 'low'],
        ];
        $headers = [
            'x-api-key: ' . $this->apiKey,
            'anthropic-version: ' . self::VERSION,
            'Content-Type: application/json',
        ];
        if (in_array($this->model, self::FALLBACK_MODELS, true)) {
            $payload['fallbacks'] = 'default';
            $headers[] = 'anthropic-beta: ' . self::FALLBACK_BETA;
        }

        $reply = $this->transport !== null ? ($this->transport)(self::URL, $headers, $payload) : $this->curl($headers, $payload);

        if ($reply['body'] === null || $reply['status'] === 0) {
            $this->log('Could not reach the Anthropic API (or it took too long).');
            throw new EtudeException('The etude took too long to write. Please try again, perhaps with fewer scales.');
        }
        $data = json_decode($reply['body'], true);
        if ($reply['status'] !== 200 || !is_array($data)) {
            $detail = is_array($data) && is_string($data['error']['message'] ?? null) ? $data['error']['message'] : '';
            $this->log('Anthropic API status ' . $reply['status'] . ': ' . mb_substr(str_replace($this->apiKey, '[redacted]', $detail), 0, 300) . ' (model ' . $this->model . ')');
            throw new EtudeException($reply['status'] === 429 || $reply['status'] === 529
                ? 'The composer is busy just now. Please try again in a minute.'
                : 'The etude could not be written just now. Please try again later.');
        }

        $stop = $data['stop_reason'] ?? '';
        if ($stop === 'refusal') {
            $this->log('Refused: ' . json_encode($data['stop_details'] ?? null));
            throw new EtudeException('The etude could not be written for this set. Try a different set.');
        }
        if ($stop === 'max_tokens') {
            $this->log('Hit max_tokens.');
            throw new EtudeException('The etude came out too long. Try again with fewer scales.');
        }

        $text = '';
        foreach ($data['content'] ?? [] as $block) {
            if (is_array($block) && ($block['type'] ?? '') === 'text' && is_string($block['text'] ?? null)) {
                $text .= $block['text'];
            }
        }
        if ($text === '') {
            $this->log('No text in the reply (stop_reason ' . (is_string($stop) ? $stop : '?') . ').');
            throw new EtudeException('The etude came back empty. Please try again.');
        }

        return $text;
    }

    private function log(string $line): void
    {
        if ($this->logger !== null) {
            ($this->logger)($line);
        }
    }

    /**
     * @param list<string> $headers
     * @param array<string,mixed> $payload
     * @return array{status:int, body:?string}
     */
    private function curl(array $headers, array $payload): array
    {
        $curl = curl_init(self::URL);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        ]);
        $body = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $failed = curl_errno($curl) !== 0;
        curl_close($curl);

        return ['status' => $failed ? 0 : $status, 'body' => is_string($body) ? $body : null];
    }
}
