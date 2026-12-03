<?php

declare(strict_types=1);

namespace Modules\Quiz\Llm;

/**
 * Anthropic Messages API. Structured output is done by offering a single tool
 * whose input schema is the response schema; the tool's input is the answer.
 * `tool_choice` is `auto`, not forced, because some models reject a forced tool
 * (HTTP 400 "type tool and any are not supported for this model"). If a model
 * answers in plain text instead, a JSON object in that text is accepted.
 */
final class Anthropic extends Client
{
    public const DEFAULT_MODEL = 'claude-haiku-5-5';
    private const URL = 'https://api.anthropic.com/v1/messages';
    private const VERSION = '2023-06-01';

    public function name(): string
    {
        return 'Anthropic';
    }

    public function generateJson(string $system, string $user, array $schema): array
    {
        $tool = is_string($schema['name'] ?? null) ? $schema['name'] : 'respond';

        $reply = $this->post(self::URL, [
            'x-api-key: ' . $this->apiKey,
            'anthropic-version: ' . self::VERSION,
        ], [
            'model' => $this->model,
            'max_tokens' => 10000,
            'system' => $system,
            'messages' => [['role' => 'user', 'content' => $user]],
            'tools' => [[
                'name' => $tool,
                'description' => 'Return the answer in this exact structure. Always answer by calling this tool.',
                'input_schema' => $schema['schema'] ?? ['type' => 'object'],
            ]],
            'tool_choice' => ['type' => 'auto'],
        ]);
        if (isset($reply['error'])) {
            return ['error' => (string) $reply['error']];
        }

        foreach ($reply['content'] ?? [] as $block) {
            if (is_array($block) && ($block['type'] ?? '') === 'tool_use' && is_array($block['input'] ?? null)) {
                return ['data' => $block['input']];
            }
        }

        // Fallback: the model replied with text containing the JSON object.
        foreach ($reply['content'] ?? [] as $block) {
            if (is_array($block) && ($block['type'] ?? '') === 'text' && is_string($block['text'] ?? null)) {
                $text = $block['text'];
                $start = strpos($text, '{');
                $end = strrpos($text, '}');
                $data = $start !== false && $end !== false && $end > $start
                    ? json_decode(substr($text, $start, $end - $start + 1), true)
                    : null;
                if (is_array($data)) {
                    return ['data' => $data];
                }
            }
        }

        return ['error' => 'The Anthropic API returned no usable answer.'];
    }
}
