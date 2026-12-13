<?php

declare(strict_types=1);

namespace Modules\Billing;

/**
 * What other modules call, like Modules\Account\Auth: ask what an account is entitled to and
 * never read billing.sqlite or Stripe yourself.
 *
 *   Billing::planFor($user['id'])    // 'free', or a plan key from BILLING_PLANS
 *   Billing::subscriptionFor($id)    // the entitled subscription's details, or null
 *
 * A failure here must never break a page, so errors read as "free".
 */
final class Billing
{
    public static function planFor(int $userId, ?Store $store = null): string
    {
        return self::subscriptionFor($userId, $store)['plan'] ?? Plans::FREE;
    }

    /** @return array{stripe_subscription_id:string,status:string,plan:string,current_period_end:?int,cancel_at_period_end:bool}|null */
    public static function subscriptionFor(int $userId, ?Store $store = null): ?array
    {
        try {
            return ($store ?? new Store())->activeFor($userId);
        } catch (\Throwable $e) {
            \Core\Log::error('Billing lookup failed: ' . $e->getMessage(), 'billing');

            return null;
        }
    }
}
