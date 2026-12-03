<?php

declare(strict_types=1);

namespace Modules\Quiz\Llm;

/** OpenAI Chat Completions with structured output (`json_schema`). */
final class OpenAi extends Client
{
    public const DEFAULT_MODEL = 'gpt-4o-mini';
    private const URL = 'https://api.openai.com/v1/chat/completions';

    public function name(): string
    {
        return 'OpenAI';
    }

    public function generateJson(string $system, string $user, array $schema): array
    {
        $reply = $this->post(self::URL, ['Authorization: Bearer ' . $this->apiKey], [
            'model' => $this->model,
            'messages' => [
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => $user],
            ],
            'max_completion_tokens' => 10000,
            'response_format' => ['type' => 'json_schema', 'json_schema' => $schema],
        ]);
        if (isset($reply['error'])) {
            return ['error' => (string) $reply['error']];
        }

        $content = $reply['choices'][0]['message']['content'] ?? null;
        $data = is_string($content) ? json_decode($content, true) : null;

        return is_array($data) ? ['data' => $data] : ['error' => 'The OpenAI API returned no usable answer.'];
    }
}
