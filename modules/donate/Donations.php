<?php

declare(strict_types=1);

namespace Modules\Donate;

use Core\HttpException;
use Core\Log;

/**
 * The donation flow: start a hosted Checkout Session, and apply what Stripe
 * reports about it. Status always comes from the Stripe object that owns it,
 * retrieved fresh, never from an event's payload.
 */
final class Donations
{
    public const CURRENCY = 'cad';
    public const MIN_CENTS = 100;
    public const MAX_CENTS = 50_000;
    public const ATTEMPTS_PER_HOUR = 10;
    /** A started checkout can be resumed from the same request id for this long. */
    public const RESUME_SECONDS = 3600;

    private const SESSION_EVENTS = [
        'checkout.session.completed',
        'checkout.session.async_payment_succeeded',
        'checkout.session.async_payment_failed',
        'checkout.session.expired',
    ];

    public function __construct(private readonly Store $store, private readonly StripeApi $stripe)
    {
    }

    /**
     * Turn the form's values into a checked amount (cents) and mode.
     *
     * @param array<string, mixed> $input amount (dollars, e.g. "12.50"), frequency ("once"|"month")
     * @return array{amount: int, mode: string}
     */
    public static function validate(array $input): array
    {
        $raw = $input['amount'] ?? '';
        $raw = is_int($raw) || is_float($raw) ? (string) $raw : (is_string($raw) ? trim($raw) : '');
        $raw = ltrim($raw, '$');
        if (!preg_match('/^(\d{1,4})(?:\.(\d{1,2}))?$/', $raw, $m)) {
            throw new HttpException(422, 'Enter an amount in dollars, like 10 or 12.50.');
        }
        $cents = (int) $m[1] * 100 + (int) str_pad($m[2] ?? '0', 2, '0');
        if ($cents < self::MIN_CENTS || $cents > self::MAX_CENTS) {
            throw new HttpException(422, sprintf('Amounts run from $%d to $%s.', self::MIN_CENTS / 100, number_format(self::MAX_CENTS / 100)));
        }

        $frequency = $input['frequency'] ?? 'once';
        if (!in_array($frequency, ['once', 'month'], true)) {
            throw new HttpException(422, 'Choose one-time or monthly.');
        }

        return ['amount' => $cents, 'mode' => $frequency === 'month' ? 'subscription' : 'payment'];
    }

    public static function validRequestKey(string $key): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9_-]{16,64}$/', $key);
    }

    /**
     * Start (or resume) a donation and return its Checkout URL.
     *
     * @param array<string, mixed> $input see validate()
     * @throws HttpException on bad input, a reused request id or too many attempts
     * @throws StripeUnavailable when Stripe can't be reached; the same request id may be retried
     */
    public function start(array $input, string $requestKey, string $ipHash, string $baseUrl, ?int $now = null): string
    {
        $now ??= time();
        if (!self::validRequestKey($requestKey)) {
            throw new HttpException(400, 'Reload the page and try again.');
        }
        $choice = self::validate($input);

        $row = $this->store->byRequestKey($requestKey);
        if ($row !== null) {
            if ((int) $row['amount'] !== $choice['amount'] || $row['mode'] !== $choice['mode']) {
                throw new HttpException(409, 'Reload the page and try again.');
            }
            if ($row['status'] !== 'pending') {
                throw new HttpException(409, 'That donation is already finished.');
            }
            if ($row['checkout_url'] !== null) {
                if ($now - (int) $row['created_at'] > self::RESUME_SECONDS) {
                    throw new HttpException(409, 'That checkout has expired. Reload the page and try again.');
                }

                return (string) $row['checkout_url'];
            }
            // The row exists but Stripe was never confirmed (crash or timeout): retry with the same idempotency key.
        } else {
            if (!$this->store->allowAttempt($ipHash, self::ATTEMPTS_PER_HOUR, $now)) {
                throw new HttpException(429, 'Too many tries. Please wait a while and try again.');
            }
            $row = $this->store->create(bin2hex(random_bytes(16)), $requestKey, $choice['mode'], $choice['amount'], self::CURRENCY, $now);
        }

        $session = $this->stripe->post('/v1/checkout/sessions', self::sessionParams($row, $baseUrl), 'donate-' . $row['token']);
        $id = (string) ($session['id'] ?? '');
        $url = (string) ($session['url'] ?? '');
        if ($id === '' || !str_starts_with($url, 'https://checkout.stripe.com/')) {
            Log::error('Stripe returned a Checkout Session without a usable id or url.', 'donate');
            throw new StripeUnavailable('Stripe sent an unexpected reply.');
        }
        $this->store->attachSession((int) $row['id'], $id, $url);

        return $url;
    }

    /**
     * Checkout Session parameters, built only from the stored row so a retry
     * resends exactly the same request.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function sessionParams(array $row, string $baseUrl): array
    {
        $monthly = $row['mode'] === 'subscription';
        $price = [
            'currency' => $row['currency'],
            'unit_amount' => (int) $row['amount'],
            'product_data' => ['name' => $monthly ? 'Monthly donation to barrven.com' : 'Donation to barrven.com'],
        ];
        if ($monthly) {
            $price['recurring'] = ['interval' => 'month'];
        }

        $params = [
            'ui_mode' => 'hosted_page',
            // Managed Payments (Stripe as merchant of record) is for digital goods and needs product tax codes;
            // a donation isn't one, and an account may have it on by default.
            'managed_payments' => ['enabled' => false],
            'mode' => $row['mode'],
            'line_items' => [['quantity' => 1, 'price_data' => $price]],
            'client_reference_id' => $row['token'],
            'metadata' => ['donation_token' => $row['token']],
            'success_url' => $baseUrl . '/donate/thanks?t=' . $row['token'],
            'cancel_url' => $baseUrl . '/donate',
        ];
        if ($monthly) {
            $params['subscription_data'] = ['metadata' => ['donation_token' => $row['token']]];
        } else {
            $params['submit_type'] = 'donate';
        }

        return $params;
    }

    /** Fetch the session fresh from Stripe and apply it. Used by the thank-you page. */
    public function reconcile(string $sessionId): void
    {
        $sub = $this->apply($this->stripe->get('/v1/checkout/sessions/' . rawurlencode($sessionId)))['sync'];
        if ($sub !== null) {
            $this->syncSubscription($sub);
        }
    }

    /**
     * Handle one verified webhook event. Current state is fetched from Stripe
     * first (outside any database lock); then, in one transaction, the event is
     * recorded and applied, so a duplicate delivery changes nothing and a failure
     * leaves the event unrecorded for Stripe to retry.
     *
     * @param array<string, mixed> $event
     * @throws \Throwable when it should be retried (the caller answers 500)
     */
    public function handleEvent(array $event, ?int $now = null): void
    {
        $now ??= time();
        $eventId = (string) ($event['id'] ?? '');
        // A "thin" event (Dashboard payload style "Thin") is named "v1.<type>" and has
        // no data.object, only related_object.id; the object is fetched fresh anyway.
        $type = (string) preg_replace('/^v1\./', '', (string) ($event['type'] ?? ''));
        $objectId = (string) ($event['data']['object']['id'] ?? $event['related_object']['id'] ?? '');
        if ($eventId === '' || $type === '') {
            throw new HttpException(400, 'Malformed event.');
        }

        $session = null;
        $subscription = null;
        if (in_array($type, self::SESSION_EVENTS, true) && str_starts_with($objectId, 'cs_')) {
            $session = $this->stripe->get('/v1/checkout/sessions/' . rawurlencode($objectId));
        } elseif (in_array($type, ['customer.subscription.updated', 'customer.subscription.deleted'], true) && str_starts_with($objectId, 'sub_')) {
            $subscription = $this->stripe->get('/v1/subscriptions/' . rawurlencode($objectId));
        }

        $db = $this->store->db();
        $sync = null;
        $db->beginTransaction();
        try {
            if ($this->store->claimEvent($eventId, $type, $now)) {
                if ($session !== null) {
                    $sync = $this->apply($session, $now)['sync'];
                    if ($type === 'checkout.session.async_payment_failed') {
                        $this->markFailed($session, $now);
                    }
                } elseif ($subscription !== null && is_string($subscription['status'] ?? null)) {
                    $this->store->setSubscriptionStatus($objectId, $subscription['status']);
                }
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }

        if ($sync !== null) {
            try {
                $this->syncSubscription($sync);
            } catch (\Throwable $e) {
                // The donation is already recorded; later customer.subscription.* events refresh the status.
                Log::error('Could not read subscription ' . $sync . ': ' . $e->getMessage(), 'donate');
            }
        }
    }

    /**
     * Apply a Checkout Session object (already retrieved fresh) to its donation.
     *
     * @param array<string, mixed> $session
     * @return array{ours: bool, sync: ?string} sync: a subscription whose status should be read after commit
     * @throws \RuntimeException when it is ours but we have no row for it: the caller should let Stripe retry
     */
    public function apply(array $session, ?int $now = null): array
    {
        $now ??= time();
        $sessionId = (string) ($session['id'] ?? '');
        $token = (string) ($session['client_reference_id'] ?? '');
        if ($sessionId === '' || $token === '') {
            return ['ours' => false, 'sync' => null];
        }

        $row = $this->store->bySession($sessionId) ?? $this->store->byToken($token);
        if ($row === null) {
            throw new \RuntimeException('No donation for Checkout Session ' . $sessionId);
        }
        if ($row['session_id'] !== null && $row['session_id'] !== $sessionId) {
            Log::error('Checkout Session ' . $sessionId . ' does not match the stored one for a donation; ignored.', 'donate');

            return ['ours' => true, 'sync' => null];
        }
        if ((int) ($session['amount_total'] ?? -1) !== (int) $row['amount'] || strtolower((string) ($session['currency'] ?? '')) !== $row['currency']) {
            Log::error('Checkout Session ' . $sessionId . ' amount or currency differs from the donation; ignored.', 'donate');

            return ['ours' => true, 'sync' => null];
        }
        $this->store->attachSessionIfMissing((int) $row['id'], $sessionId);

        $status = (string) ($session['status'] ?? '');
        $paid = in_array((string) ($session['payment_status'] ?? ''), ['paid', 'no_payment_required'], true);
        $subscription = is_string($session['subscription'] ?? null) ? $session['subscription'] : null;
        $sync = null;

        if ($status === 'complete' && $paid) {
            $this->store->transition((int) $row['id'], 'completed', $subscription, $now);
            $sync = $subscription;
        } elseif ($status === 'expired') {
            $this->store->transition((int) $row['id'], 'expired', null, $now);
        }
        // complete but unpaid (a delayed method) stays pending until Stripe says paid or failed.

        return ['ours' => true, 'sync' => $sync];
    }

    /** A delayed payment failed: Stripe's session stays "complete" but payment_status is "unpaid". */
    public function markFailed(array $session, ?int $now = null): void
    {
        $row = $this->store->bySession((string) ($session['id'] ?? ''));
        if ($row !== null && ($session['payment_status'] ?? '') === 'unpaid') {
            $this->store->transition((int) $row['id'], 'failed', null, $now ?? time());
        }
    }

    /** Store a subscription's own status from a freshly retrieved subscription. */
    public function syncSubscription(string $subscriptionId): void
    {
        $subscription = $this->stripe->get('/v1/subscriptions/' . rawurlencode($subscriptionId));
        $status = (string) ($subscription['status'] ?? '');
        if ($status !== '') {
            $this->store->setSubscriptionStatus($subscriptionId, $status);
        }
    }
}
