<?php

declare(strict_types=1);

namespace Modules\Quiz;

/** The quiz's name for Core\ClientIp (kept so the quiz code and tests don't change). */
final class ClientIp
{
    public const CLOUDFLARE_RANGES = \Core\ClientIp::CLOUDFLARE_RANGES;

    /** @param array<string,mixed> $server usually $_SERVER */
    public static function resolve(array $server): string
    {
        return \Core\ClientIp::resolve($server);
    }

    public static function isCloudflare(string $ip): bool
    {
        return \Core\ClientIp::isCloudflare($ip);
    }
}
