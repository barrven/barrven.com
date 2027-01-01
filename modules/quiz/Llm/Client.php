<?php

declare(strict_types=1);

namespace Modules\Quiz\Llm;

/**
 * One LLM provider. A subclass turns a system prompt, a user message and a
 * JSON schema into that provider's request and pulls the structured answer
 * back out, so the rest of the module never sees provider-specific formats.
 */
abstract class Client
{
    /** @var \Closure(string, list<string>, array<string,mixed>): array{status:int, body:?string}|null */
    private ?\Closure $transport;

    /** @var \Closure(string): void|null */
    private ?\Closure $logger;

    /**
     * @param \Closure|null $transport replaces the HTTP call (used by tests):
     *        fn(string $url, list<string> $headers, array $payload): array{status:int, body:?string}
     * @param bool $verboseErrors append the provider's own error message to the
     *        user-facing error (for APP_DEBUG); it is always passed to $logger
     * @param \Closure|null $logger receives one line per failed request
     */
    public function __construct(
        protected readonly string $apiKey,
        protected readonly string $model,
        ?\Closure $transport = null,
        private readonly bool $verboseErrors = false,
        ?\Closure $logger = null,
        private readonly int $timeout = 60,
        protected readonly ?string $effort = null,
    ) {
        $this->transport = $transport;
        $this->logger = $logger;
    }

    /**
     * Ask for one JSON object matching $schema.
     *
     * @param array<string,mixed> $schema OpenAI-style: {"name": .., "strict": .., "schema": {JSON Schema}}
     * @return array{data:array<string,mixed>}|array{error:string} the parsed object, or a safe error message
     */
    abstract public function generateJson(string $system, string $user, array $schema): array;

    /** Human-readable provider name, used in error messages. */
    abstract public function name(): string;

    /**
     * POST a JSON payload and decode the JSON reply. The user-facing error is
     * generic (provider + HTTP status). The provider's own message, with the API
     * key redacted, goes to the logger and, when $verboseErrors is set, the error.
     *
     * @param list<string> $headers
     * @param array<string,mixed> $payload
     * @return array<string,mixed> the decoded reply, or ['error' => message]
     */
    protected function post(string $url, array $headers, array $payload): array
    {
        $headers[] = 'Content-Type: application/json';
        $reply = $this->transport !== null
            ? ($this->transport)($url, $headers, $payload)
            : $this->curl($url, $headers, $payload);

        if ($reply['body'] === null || $reply['status'] === 0) {
            return ['error' => 'Could not reach the ' . $this->name() . ' API.'];
        }
        if ($reply['status'] !== 200) {
            $error = 'The ' . $this->name() . ' API request failed with status ' . $reply['status'] . '.';
            $detail = $this->providerMessage($reply['body']);
            if ($detail !== '') {
                if ($this->logger !== null) {
                    ($this->logger)($error . ' ' . $detail . ' (model: ' . $this->model . ')');
                }
                if ($this->verboseErrors) {
                    $error .= ' ' . $detail;
                }
            }

            return ['error' => $error];
        }
        $decoded = json_decode($reply['body'], true);

        return is_array($decoded) ? $decoded : ['error' => 'The ' . $this->name() . ' API returned an unreadable response.'];
    }

    /** The provider's `error.message` (OpenAI and Anthropic both use it), key redacted, capped. */
    private function providerMessage(string $body): string
    {
        $decoded = json_decode($body, true);
        $message = is_array($decoded) && is_string($decoded['error']['message'] ?? null) ? $decoded['error']['message'] : '';
        if ($this->apiKey !== '') {
            $message = str_replace($this->apiKey, '[redacted]', $message);
        }

        return mb_substr(trim($message), 0, 300);
    }

    /**
     * @param list<string> $headers
     * @param array<string,mixed> $payload
     * @return array{status:int, body:?string}
     */
    private function curl(string $url, array $headers, array $payload): array
    {
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_THROW_ON_ERROR),
        ]);
        $body = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $failed = curl_errno($curl) !== 0;
        curl_close($curl);

        return ['status' => $failed ? 0 : $status, 'body' => is_string($body) ? $body : null];
    }
}
