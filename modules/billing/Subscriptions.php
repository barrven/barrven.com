<?php

declare(strict_types=1);

namespace Modules\Billing;

/**
 * Applies Stripe subscription events to billing.sqlite. The caller has already checked the
 * event's signature (BillingController::webhook), so the event body can be trusted.
 */
final class Subscriptions
{
    public const EVENTS = ['customer.subscription.created', 'customer.subscription.updated', 'customer.subscription.deleted'];

    public function __construct(private readonly Store $store, private readonly Plans $plans)
    {
    }

    /**
     * @param array<string, mixed> $event a decoded Stripe event
     * @return string what happened: applied | duplicate | stale | ignored | unknown-customer
     */
    public function handleEvent(array $event): string
    {
        $type = (string) ($event['type'] ?? '');
        $eventId = (string) ($event['id'] ?? '');
        $object = $event['data']['object'] ?? null;
        if (!in_array($type, self::EVENTS, true) || $eventId === '' || !is_array($object)
            || !is_string($object['id'] ?? null) || !str_starts_with($object['id'], 'sub_')) {
            return 'ignored';   // other events, and "thin" events that carry no object to read
        }

        return $this->store->transaction(function () use ($event, $eventId, $object): string {
            $customerId = is_string($object['customer'] ?? null) ? $object['customer'] : '';
            $userId = $customerId !== '' ? $this->store->userForCustomer($customerId) : null;
            if ($userId === null) {
                // The checkout that makes a subscription will put our account id in its metadata.
                $meta = $object['metadata']['user_id'] ?? null;
                if (is_string($meta) && ctype_digit($meta) && (int) $meta > 0 && $customerId !== '') {
                    $userId = (int) $meta;
                    $this->store->linkCustomer($userId, $customerId);
                }
            }
            if ($userId === null) {
                // Not recorded as applied: Stripe retries it, and by then the checkout may have linked the customer.
                return 'unknown-customer';
            }
            if (!$this->store->recordEvent($eventId)) {
                return 'duplicate';
            }

            $item = $object['items']['data'][0] ?? [];
            $priceId = is_string($item['price']['id'] ?? null) ? $item['price']['id'] : '';
            // Newer API versions put the period on the item, older ones on the subscription.
            $end = $item['current_period_end'] ?? $object['current_period_end'] ?? null;

            $saved = $this->store->saveSubscription($object['id'], [
                'user_id' => $userId,
                'status' => (string) ($object['status'] ?? 'incomplete'),
                'plan' => $priceId === '' ? Plans::UNKNOWN : $this->plans->forPrice($priceId),
                'price_id' => $priceId,
                'current_period_end' => is_int($end) ? $end : null,
                'cancel_at_period_end' => ($object['cancel_at_period_end'] ?? false) === true,
            ], (int) ($event['created'] ?? time()));

            return $saved ? 'applied' : 'stale';
        });
    }
}
