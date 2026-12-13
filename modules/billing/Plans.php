<?php

declare(strict_types=1);

namespace Modules\Billing;

/**
 * The plans we sell, as a map from Stripe price id to a plan key. Configured in .env as
 * BILLING_PLANS="pro=price_123,team=price_456" so that test and live mode can have different
 * prices without a code change. A price that isn't listed is not a plan we know ('unknown').
 */
final class Plans
{
    public const FREE = 'free';
    public const UNKNOWN = 'unknown';

    /** @param array<string, string> $byPrice price id => plan key */
    public function __construct(private readonly array $byPrice)
    {
    }

    public static function fromEnv(): self
    {
        return self::parse((string) getenv('BILLING_PLANS'));
    }

    /** "pro=price_1,team=price_2" => [price_1 => pro, price_2 => team]; anything malformed is skipped. */
    public static function parse(string $spec): self
    {
        $map = [];
        foreach (explode(',', $spec) as $pair) {
            [$plan, $price] = array_pad(explode('=', trim($pair), 2), 2, '');
            $plan = trim($plan);
            $price = trim($price);
            if (preg_match('/^[a-z][a-z0-9_-]{0,29}$/', $plan) && preg_match('/^price_[A-Za-z0-9]+$/', $price)) {
                $map[$price] = $plan;
            }
        }

        return new self($map);
    }

    public function forPrice(string $priceId): string
    {
        return $this->byPrice[$priceId] ?? self::UNKNOWN;
    }

    /** @return list<string> */
    public function keys(): array
    {
        return array_values(array_unique($this->byPrice));
    }
}
