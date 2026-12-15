<?php

declare(strict_types=1);

namespace Modules\Billing;

use Core\Log;
use Core\Response;
use Modules\Donate\Signature;
use Modules\Donate\StripeApi;

/**
 * POST /billing/webhook: Stripe tells us about subscription changes. It is in
 * Core\Security::CSRF_EXEMPT and authenticates by the signature of its own endpoint secret
 * (STRIPE_BILLING_WEBHOOK_SECRET), the same check the donation webhook uses.
 */
final class BillingController
{
    private const MAX_WEBHOOK_BYTES = 262144;

    public function webhook(): Response
    {
        $secret = (string) getenv('STRIPE_BILLING_WEBHOOK_SECRET');
        if ($secret === '') {
            Log::error('Billing webhook received but STRIPE_BILLING_WEBHOOK_SECRET is not set.', 'billing');

            return Response::text('Not configured', 503);
        }

        $payload = (string) file_get_contents('php://input', false, null, 0, self::MAX_WEBHOOK_BYTES + 1);
        if (strlen($payload) > self::MAX_WEBHOOK_BYTES) {
            return Response::text('Too large', 413);
        }
        if (!Signature::valid($payload, (string) ($_SERVER['HTTP_STRIPE_SIGNATURE'] ?? ''), $secret)) {
            return Response::text('Bad signature', 400);
        }

        $event = json_decode($payload, true);
        if (!is_array($event)) {
            return Response::text('Bad payload', 400);
        }

        try {
            $result = (new Subscriptions(new Store(), Plans::fromEnv(), Subscriptions::fetchWith(StripeApi::fromEnv())))->handleEvent($event);
            Log::info('Billing event ' . (string) ($event['type'] ?? '?') . ': ' . $result, 'billing');
        } catch (\Throwable $e) {
            // Not recorded as applied (the transaction rolled back), so Stripe will deliver it again.
            Log::error('Billing event ' . (string) ($event['type'] ?? '?') . ' failed: ' . $e->getMessage(), 'billing');

            return Response::text('Try again', 500);
        }

        return Response::text('ok');
    }
}
