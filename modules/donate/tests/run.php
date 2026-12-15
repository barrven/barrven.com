<?php

declare(strict_types=1);

/**
 * Dependency-free tests:  php modules/donate/tests/run.php
 * Exits non-zero if any check fails. Uses an in-memory database and a fake
 * Stripe transport: nothing here ever reaches Stripe or storage/db.
 */

require dirname(__DIR__, 3) . '/src/bootstrap.php';

use Core\HttpException;
use Modules\Donate\Donations;
use Modules\Donate\Signature;
use Modules\Donate\Store;
use Modules\Donate\StripeApi;
use Modules\Donate\StripeUnavailable;

$passed = 0;
$failed = 0;

function check(string $name, bool $ok): void
{
    global $passed, $failed;
    if ($ok) {
        $passed++;
        echo "  ok   $name\n";
    } else {
        $failed++;
        echo "  FAIL $name\n";
    }
}

function memoryDb(): PDO
{
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $files = glob(dirname(__DIR__) . '/migrations/*.sql') ?: [];
    sort($files, SORT_NATURAL);
    foreach ($files as $file) {
        $pdo->exec((string) file_get_contents($file));
    }

    return $pdo;
}

function status(callable $fn): ?int
{
    try {
        $fn();
    } catch (HttpException $e) {
        return $e->getCode();
    }

    return null;
}

/** A fake Stripe: records calls, serves canned objects, can be told to fail. */
final class FakeStripe
{
    /** @var list<array{method: string, path: string, body: string, headers: array<int, string>}> */
    public array $calls = [];
    /** @var array<string, array<string, mixed>> */
    public array $objects = [];
    public int $failures = 0;
    public int $created = 0;

    public function api(): StripeApi
    {
        return new StripeApi('sk_test_fake', function (string $method, string $url, string $body, array $headers): array {
            $path = (string) parse_url($url, PHP_URL_PATH);
            $this->calls[] = ['method' => $method, 'path' => $path, 'body' => $body, 'headers' => $headers];
            if ($this->failures > 0) {
                $this->failures--;
                throw new RuntimeException('network down');
            }
            if ($method === 'POST' && $path === '/v1/checkout/sessions') {
                $this->created++;
                $id = 'cs_test_' . $this->created;
                $this->objects[$id] = ['id' => $id, 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.com/c/pay/' . $id];

                return [200, json_encode($this->objects[$id])];
            }
            $key = basename($path);
            if ($method === 'GET' && isset($this->objects[$key])) {
                return [200, json_encode($this->objects[$key])];
            }

            return [404, json_encode(['error' => ['type' => 'invalid_request_error', 'message' => 'No such object']])];
        });
    }

    public function lastPostParams(): array
    {
        foreach (array_reverse($this->calls) as $call) {
            if ($call['method'] === 'POST') {
                parse_str($call['body'], $params);

                return $params;
            }
        }

        return [];
    }
}

const BASE = 'https://example.test';
const KEY1 = 'abcdefghijklmnop1234';

function setup(): array
{
    $store = new Store(memoryDb());
    $stripe = new FakeStripe();

    return [$store, $stripe, new Donations($store, $stripe->api())];
}

/** Make the fake Stripe report this donation's session as paid. */
function pay(FakeStripe $stripe, array $row, array $over = []): array
{
    $session = [
        'id' => $row['session_id'], 'object' => 'checkout.session', 'client_reference_id' => $row['token'],
        'amount_total' => (int) $row['amount'], 'currency' => $row['currency'], 'status' => 'complete', 'payment_status' => 'paid',
        'subscription' => $row['mode'] === 'subscription' ? 'sub_1' : null,
    ];
    $session = array_replace($session, $over);
    $stripe->objects[$row['session_id']] = $session;

    return $session;
}

function event(string $id, string $type, string $objectId): array
{
    return ['id' => $id, 'type' => $type, 'data' => ['object' => ['id' => $objectId]]];
}

// ---- Amounts and input -------------------------------------------------------
echo "Validation\n";
check('whole dollars', Donations::validate(['amount' => '10']) === ['amount' => 1000, 'mode' => 'payment']);
check('dollars and cents', Donations::validate(['amount' => '12.5', 'frequency' => 'once'])['amount'] === 1250);
check('a leading $ is allowed', Donations::validate(['amount' => '$5'])['amount'] === 500);
check('monthly becomes a subscription', Donations::validate(['amount' => '5', 'frequency' => 'month'])['mode'] === 'subscription');
check('rejects text', status(fn () => Donations::validate(['amount' => 'ten'])) === 422);
check('rejects three decimals', status(fn () => Donations::validate(['amount' => '1.005'])) === 422);
check('rejects negative', status(fn () => Donations::validate(['amount' => '-5'])) === 422);
check('rejects under the minimum', status(fn () => Donations::validate(['amount' => '0.99'])) === 422);
check('rejects over the maximum', status(fn () => Donations::validate(['amount' => '501'])) === 422);
check('accepts the maximum', Donations::validate(['amount' => '500'])['amount'] === 50000);
check('rejects an unknown frequency', status(fn () => Donations::validate(['amount' => '5', 'frequency' => 'weekly'])) === 422);
check('rejects an array amount', status(fn () => Donations::validate(['amount' => ['1']])) === 422);

// ---- Starting a checkout -----------------------------------------------------
echo "Start\n";
[$store, $stripe, $donations] = setup();
$url = $donations->start(['amount' => '25', 'frequency' => 'once'], KEY1, 'iphash', BASE, 1000);
$row = $store->byRequestKey(KEY1);
$params = $stripe->lastPostParams();
check('returns the Stripe URL', str_starts_with($url, 'https://checkout.stripe.com/'));
check('row saved before/with the session id', $row !== null && $row['session_id'] === 'cs_test_1' && $row['status'] === 'pending');
check('amount and currency sent in cents', $params['line_items'][0]['price_data']['unit_amount'] === '2500' && $params['line_items'][0]['price_data']['currency'] === 'cad');
check('hosted ui mode, payment mode', $params['ui_mode'] === 'hosted_page' && $params['mode'] === 'payment' && $params['submit_type'] === 'donate');
check('Managed Payments is switched off for the session', $params['managed_payments']['enabled'] === 'false');
check('our token is the Stripe reference', $params['client_reference_id'] === $row['token'] && $params['metadata']['donation_token'] === $row['token']);
check('success and cancel URLs are ours', $params['success_url'] === BASE . '/donate/thanks?t=' . $row['token'] && $params['cancel_url'] === BASE . '/donate');
check('idempotency key from the row, not random', in_array('Idempotency-Key: donate-' . $row['token'], $stripe->calls[0]['headers'], true));
check('the secret key goes in the Authorization header', in_array('Authorization: Bearer sk_test_fake', $stripe->calls[0]['headers'], true));

$again = $donations->start(['amount' => '25', 'frequency' => 'once'], KEY1, 'iphash', BASE, 1100);
check('repeating the request returns the same URL', $again === $url);
check('...and does not call Stripe or add a row', $stripe->created === 1 && (int) $store->db()->query('SELECT COUNT(*) FROM donations')->fetchColumn() === 1);
check('same request id with another amount is refused', status(fn () => $donations->start(['amount' => '30'], KEY1, 'iphash', BASE, 1100)) === 409);
check('an old checkout is not resumed', status(fn () => $donations->start(['amount' => '25'], KEY1, 'iphash', BASE, 1000 + Donations::RESUME_SECONDS + 1)) === 409);
check('bad request ids are refused', status(fn () => $donations->start(['amount' => '25'], 'short', 'iphash', BASE, 1000)) === 400);

[$store, $stripe, $donations] = setup();
$donations->start(['amount' => '5', 'frequency' => 'month'], KEY1, 'iphash', BASE, 1000);
$params = $stripe->lastPostParams();
check('monthly sends a recurring price, no submit_type', $params['mode'] === 'subscription' && $params['line_items'][0]['price_data']['recurring']['interval'] === 'month' && !isset($params['submit_type']));
check('monthly puts the token on the subscription', $params['subscription_data']['metadata']['donation_token'] === $store->byRequestKey(KEY1)['token']);

// A timeout leaves the row without a session: the retry must resend the same request and key.
[$store, $stripe, $donations] = setup();
$stripe->failures = 1;
$threw = false;
try {
    $donations->start(['amount' => '10'], KEY1, 'iphash', BASE, 1000);
} catch (StripeUnavailable) {
    $threw = true;
}
$row = $store->byRequestKey(KEY1);
check('a Stripe outage is reported as retryable', $threw);
check('the row was recorded before Stripe was called', $row !== null && $row['session_id'] === null);
$first = $stripe->calls[0];
$url = $donations->start(['amount' => '10'], KEY1, 'iphash', BASE, 1010);
$second = $stripe->calls[1];
check('the retry reuses the row and succeeds', $url !== '' && (int) $store->db()->query('SELECT COUNT(*) FROM donations')->fetchColumn() === 1);
check('the retry resends identical parameters and idempotency key', $first['body'] === $second['body'] && $first['headers'] === $second['headers']);

// Rate limit
[$store, $stripe, $donations] = setup();
$blocked = null;
for ($i = 0; $i < Donations::ATTEMPTS_PER_HOUR + 1; $i++) {
    $blocked = status(fn () => $donations->start(['amount' => '5'], sprintf('%020d', $i), 'sameip', BASE, 1000));
}
check('too many starts from one IP are refused', $blocked === 429);
check('another IP is unaffected', status(fn () => $donations->start(['amount' => '5'], 'zzzzzzzzzzzzzzzz9999', 'otherip', BASE, 1000)) === null);
check('attempts older than an hour are forgotten', status(fn () => $donations->start(['amount' => '5'], 'yyyyyyyyyyyyyyyy8888', 'sameip', BASE, 1000 + 3601)) === null);

// ---- Webhook signature -------------------------------------------------------
echo "Signature\n";
$secret = 'whsec_test';
$body = '{"id":"evt_1"}';
$t = 1_700_000_000;
$sig = hash_hmac('sha256', $t . '.' . $body, $secret);
check('a valid signature passes', Signature::valid($body, "t=$t,v1=$sig", $secret, $t + 10));
check('any one of several v1 values may match', Signature::valid($body, "t=$t,v1=deadbeef,v1=$sig", $secret, $t));
check('a changed body fails', !Signature::valid($body . ' ', "t=$t,v1=$sig", $secret, $t));
check('a wrong secret fails', !Signature::valid($body, "t=$t,v1=$sig", 'whsec_other', $t));
check('an old timestamp fails (replay)', !Signature::valid($body, "t=$t,v1=$sig", $secret, $t + Signature::TOLERANCE + 1));
check('a future timestamp fails', !Signature::valid($body, "t=$t,v1=$sig", $secret, $t - Signature::TOLERANCE - 1));
check('a missing header fails', !Signature::valid($body, '', $secret, $t));
check('a header with no timestamp fails', !Signature::valid($body, "v1=$sig", $secret, $t));
check('an empty secret never passes', !Signature::valid($body, "t=$t,v1=" . hash_hmac('sha256', $t . '.' . $body, ''), '', $t));

// ---- Events ------------------------------------------------------------------
echo "Events\n";
[$store, $stripe, $donations] = setup();
$donations->start(['amount' => '25'], KEY1, 'ip', BASE, 1000);
$row = $store->byRequestKey(KEY1);
pay($stripe, $row);
$donations->handleEvent(event('evt_1', 'checkout.session.completed', $row['session_id']), 2000);
$done = $store->byToken($row['token']);
check('a paid session completes the donation', $done['status'] === 'completed' && (int) $done['completed_at'] === 2000);

$calls = count($stripe->calls);
$donations->handleEvent(event('evt_1', 'checkout.session.completed', $row['session_id']), 2001);
check('a duplicate event does nothing', $store->byToken($row['token'])['completed_at'] == 2000);

$stripe->objects[$row['session_id']]['status'] = 'expired';
$stripe->objects[$row['session_id']]['payment_status'] = 'unpaid';
$donations->handleEvent(event('evt_2', 'checkout.session.expired', $row['session_id']), 2002);
check('an older/other event cannot undo a completed donation', $store->byToken($row['token'])['status'] === 'completed');

// Status comes from Stripe, not from the event
[$store, $stripe, $donations] = setup();
$donations->start(['amount' => '25'], KEY1, 'ip', BASE, 1000);
$row = $store->byRequestKey(KEY1);
$event = event('evt_3', 'checkout.session.completed', $row['session_id']);
$event['data']['object']['payment_status'] = 'paid'; // the payload lies; Stripe says otherwise
pay($stripe, $row, ['status' => 'complete', 'payment_status' => 'unpaid']);
$donations->handleEvent($event, 2000);
check('the event payload is not trusted: unpaid stays pending', $store->byToken($row['token'])['status'] === 'pending');
pay($stripe, $row);
$donations->handleEvent(event('evt_4', 'checkout.session.async_payment_succeeded', $row['session_id']), 2100);
check('async payment success completes it', $store->byToken($row['token'])['status'] === 'completed');

[$store, $stripe, $donations] = setup();
$donations->start(['amount' => '25'], KEY1, 'ip', BASE, 1000);
$row = $store->byRequestKey(KEY1);
pay($stripe, $row, ['status' => 'complete', 'payment_status' => 'unpaid']);
$donations->handleEvent(event('evt_5', 'checkout.session.async_payment_failed', $row['session_id']), 2000);
check('a failed delayed payment is recorded as failed', $store->byToken($row['token'])['status'] === 'failed');

[$store, $stripe, $donations] = setup();
$donations->start(['amount' => '25'], KEY1, 'ip', BASE, 1000);
$row = $store->byRequestKey(KEY1);
pay($stripe, $row, ['status' => 'expired', 'payment_status' => 'unpaid']);
$donations->handleEvent(event('evt_6', 'checkout.session.expired', $row['session_id']), 2000);
check('an expired session is recorded as expired', $store->byToken($row['token'])['status'] === 'expired');

// Amount mismatch and foreign sessions
[$store, $stripe, $donations] = setup();
$donations->start(['amount' => '25'], KEY1, 'ip', BASE, 1000);
$row = $store->byRequestKey(KEY1);
pay($stripe, $row, ['amount_total' => 100]);
$donations->handleEvent(event('evt_7', 'checkout.session.completed', $row['session_id']), 2000);
check('a session whose amount differs is rejected', $store->byToken($row['token'])['status'] === 'pending');

$stripe->objects['cs_other'] = ['id' => 'cs_other', 'status' => 'complete', 'payment_status' => 'paid', 'amount_total' => 500, 'currency' => 'cad'];
$donations->handleEvent(event('evt_8', 'checkout.session.completed', 'cs_other'), 2000);
check('a session with no reference (not ours) is ignored without error', true);

$stripe->objects['cs_unknown'] = ['id' => 'cs_unknown', 'client_reference_id' => str_repeat('a', 32), 'status' => 'complete', 'payment_status' => 'paid', 'amount_total' => 500, 'currency' => 'cad'];
$threw = false;
try {
    $donations->handleEvent(event('evt_9', 'checkout.session.completed', 'cs_unknown'), 2000);
} catch (RuntimeException) {
    $threw = true;
}
check('a reference we have no row for fails so Stripe retries', $threw);
check('...and the event was not recorded as processed', (int) $store->db()->query("SELECT COUNT(*) FROM webhook_events WHERE event_id = 'evt_9'")->fetchColumn() === 0);

// A webhook that arrives before our own save completes (row exists, session id not stored yet)
[$store, $stripe, $donations] = setup();
$row = $store->create(str_repeat('b', 32), KEY1, 'payment', 1500, 'cad', 1000);
$stripe->objects['cs_early'] = ['id' => 'cs_early', 'client_reference_id' => $row['token'], 'status' => 'complete', 'payment_status' => 'paid', 'amount_total' => 1500, 'currency' => 'cad', 'subscription' => null];
$donations->handleEvent(event('evt_10', 'checkout.session.completed', 'cs_early'), 2000);
$after = $store->byToken($row['token']);
check('an early webhook finds the row by reference and attaches the session', $after['status'] === 'completed' && $after['session_id'] === 'cs_early');
check('...and a late save cannot reopen it', status(fn () => $donations->start(['amount' => '15'], KEY1, 'ip', BASE, 2002)) === 409);

// A failure while applying leaves the event unrecorded
[$store, $stripe, $donations] = setup();
$donations->start(['amount' => '25'], KEY1, 'ip', BASE, 1000);
$row = $store->byRequestKey(KEY1);
$threw = false;
unset($stripe->objects[$row['session_id']]);
try {
    $donations->handleEvent(event('evt_11', 'checkout.session.completed', $row['session_id']), 2000); // Stripe has no such object yet
} catch (Throwable) {
    $threw = true;
}
check('an unreadable object fails the event for retry', $threw && (int) $store->db()->query('SELECT COUNT(*) FROM webhook_events')->fetchColumn() === 0);

// Subscriptions
[$store, $stripe, $donations] = setup();
$donations->start(['amount' => '5', 'frequency' => 'month'], KEY1, 'ip', BASE, 1000);
$row = $store->byRequestKey(KEY1);
pay($stripe, $row);
$stripe->objects['sub_1'] = ['id' => 'sub_1', 'status' => 'active'];
$donations->handleEvent(event('evt_12', 'checkout.session.completed', $row['session_id']), 2000);
$after = $store->byToken($row['token']);
check('a monthly gift records its subscription and status', $after['subscription_id'] === 'sub_1' && $after['subscription_status'] === 'active');
$stripe->objects['sub_1']['status'] = 'canceled';
$donations->handleEvent(event('evt_13', 'customer.subscription.deleted', 'sub_1'), 3000);
check('a cancellation updates the status', $store->byToken($row['token'])['subscription_status'] === 'canceled');
$stripe->objects['sub_1']['status'] = 'active';
$donations->handleEvent(event('evt_14', 'customer.subscription.updated', 'sub_1'), 3100);
check('the subscription status is taken fresh from Stripe', $store->byToken($row['token'])['subscription_status'] === 'active');

$donations->handleEvent(event('evt_15', 'invoice.created', 'in_1'), 3200);
check('unrelated event types are accepted and ignored', true);

// The thank-you page's own reconcile
[$store, $stripe, $donations] = setup();
$donations->start(['amount' => '25'], KEY1, 'ip', BASE, 1000);
$row = $store->byRequestKey(KEY1);
pay($stripe, $row);
$donations->reconcile($row['session_id']);
check('reconcile (thank-you page) completes from a fresh read', $store->byToken($row['token'])['status'] === 'completed');

// ---- Thin events -------------------------------------------------------------
echo "Thin events\n";
[$store, $stripe, $donations] = setup();
$donations->start(['amount' => '5'], KEY1, 'ip', BASE, 1000);
$row = $store->byRequestKey(KEY1);
pay($stripe, $row);
$thin = ['id' => 'evt_thin', 'type' => 'v1.checkout.session.completed', 'related_object' => ['id' => $row['session_id'], 'type' => 'checkout.session']];
$donations->handleEvent($thin, 3000);
check('a thin v1 event completes the donation', $store->byToken($row['token'])['status'] === 'completed');

// ---- Admin listing and totals ---------------------------------------------------
echo "Admin report\n";
[$store, $stripe, $donations] = setup();
check('empty: no rows and no totals', $store->list() === [] && $store->summary()['received'] === [] && $store->count() === 0);
$mk = static function (string $tok, string $mode, int $amount, string $cur, int $at) use ($store): array {
    return $store->create(str_repeat($tok, 32), 'key-' . $tok, $mode, $amount, $cur, $at);
};
$a = $mk('a', 'payment', 500, 'cad', 100);
$b = $mk('b', 'subscription', 1000, 'cad', 200);
$c = $mk('c', 'payment', 2500, 'usd', 300);
$d = $mk('d', 'payment', 700, 'cad', 400);
$store->transition((int) $a['id'], 'completed', null, 110);
$store->transition((int) $b['id'], 'completed', 'sub_9', 210);
$store->setSubscriptionStatus('sub_9', 'active');
$store->transition((int) $c['id'], 'completed', null, 310);
$store->transition((int) $d['id'], 'expired', null, 410);
$list = $store->list();
check('list is newest first', array_column($list, 'id') === [(int) $d['id'], (int) $c['id'], (int) $b['id'], (int) $a['id']]);
check('filter by status', count($store->list('completed')) === 3 && $store->count('completed') === 3 && $store->count('expired') === 1);
check('filter by type', count($store->list('', 'subscription')) === 1);
check('status and type combine', count($store->list('completed', 'payment')) === 2);
check('unknown filters are ignored, not injected', count($store->list("x' OR 1=1 --", 'nope')) === 4);
check('limit applies', count($store->list('', '', 2)) === 2);
$sum = $store->summary();
check('totals are per currency', $sum['received'] === [['currency' => 'cad', 'gifts' => 2, 'total' => 1500], ['currency' => 'usd', 'gifts' => 1, 'total' => 2500]]);
check('active monthly gifts counted', $sum['monthly'] === [['currency' => 'cad', 'gifts' => 1, 'total' => 1000]]);
check('counts by status', $sum['byStatus'] === ['pending' => 0, 'completed' => 3, 'expired' => 1, 'failed' => 0]);
$store->setSubscriptionStatus('sub_9', 'canceled');
check('a canceled monthly gift stops counting', $store->summary()['monthly'] === []);

// ---- Encoding ----------------------------------------------------------------
echo "Encoding\n";
check('nested params use bracket keys', StripeApi::encode(['a' => ['b' => [['c' => 'x y']]], 'f' => true]) === 'a%5Bb%5D%5B0%5D%5Bc%5D=x%20y&f=true');
check('only /v1 paths are allowed', status(function () {
    try {
        (new StripeApi('k', fn () => [200, '{}']))->get('/v2/../etc');
    } catch (InvalidArgumentException) {
        throw new HttpException(400);
    }
}) === 400);

echo "Checkout rate limit\n";
$limits = new Store(memoryDb());
$t = 3_000_000;
$allowed = 0;
for ($i = 0; $i < 12; $i++) {
    $allowed += $limits->allowAttempt('iphash', 10, $t + $i) ? 1 : 0;
}
check('at most 10 checkouts per IP per hour', $allowed === 10);
check('another IP is not affected', $limits->allowAttempt('otherhash', 10, $t + 20));
check('the hour rolls over', $limits->allowAttempt('iphash', 10, $t + 3601 + 11));
check('the check and the insert share one write transaction', str_contains((string) file_get_contents(dirname(__DIR__) . '/Store.php'), "exec('BEGIN IMMEDIATE')"));

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
