<?php

declare(strict_types=1);

namespace Modules\Quiz\Llm;

/**
 * Builds the client for QUIZ_MODEL_PROVIDER. To add a provider: write a
 * Client subclass in this folder and register it in PROVIDERS.
 */
final class Factory
{
    /** @var array<string, class-string<Client>> */
    private const PROVIDERS = [
        'openai' => OpenAi::class,
        'anthropic' => Anthropic::class,
    ];

    public const DEFAULT_PROVIDER = 'openai';

    /** @return list<string> */
    public static function providers(): array
    {
        return array_keys(self::PROVIDERS);
    }

    /**
     * @param string $provider case-insensitive; empty means the default
     * @param string $model    empty means the provider's default model
     * @param bool $verboseErrors include the provider's error message in errors (APP_DEBUG)
     * @param \Closure|null $logger receives a line per failed request
     * @param int $timeout seconds to wait for the reply
     * @param string|null $effort how hard an Anthropic model thinks ("low" ...); null leaves the model's default
     * @throws \InvalidArgumentException for an unknown provider
     */
    public static function create(
        string $provider,
        string $apiKey,
        string $model = '',
        ?\Closure $transport = null,
        bool $verboseErrors = false,
        ?\Closure $logger = null,
        int $timeout = 60,
        ?string $effort = null,
    ): Client {
        $provider = strtolower(trim($provider)) ?: self::DEFAULT_PROVIDER;
        $class = self::PROVIDERS[$provider] ?? null;
        if ($class === null) {
            throw new \InvalidArgumentException(
                'Unknown QUIZ_MODEL_PROVIDER "' . $provider . '". Supported: ' . implode(', ', self::providers()) . '.'
            );
        }

        return new $class($apiKey, trim($model) ?: $class::DEFAULT_MODEL, $transport, $verboseErrors, $logger, $timeout, $effort);
    }
}
