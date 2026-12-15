<?php

declare(strict_types=1);

/**
 * Dependency-free test runner:  php modules/billing/tests/run.php
 * Exits non-zero if any check fails. Uses an in-memory database, never storage/db, and never calls Stripe.
 */

require dirname(__DIR__, 3) . '/src/bootstrap.php';

use Modules\Billing\Billing;
use Modules\Billing\Plans;
use Modules\Billing\Store;
use Modules\Billing\Subscriptions;

$passed = 0;
$failed = 0;

function check(string $name, bool $ok): void
{
    global $passed, $failed;
    $ok ? $passed++ : $failed++;
    echo ($ok ? '  ok   ' : '  FAIL ') . $name . "\n";
}

function freshStore(): Store
{
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->exec((string) file_get_contents(dirname(__DIR__) . '/migrations/001_billing.sql'));

    return new Store($pdo);
}

/** A subscription event as Stripe sends it. */
function subEvent(string $id, string $type, array $overrides = [], int $created = 1000): array
{
    $object = $overrides + [
        'id' => 'sub_1',
        'customer' => 'cus_1',
        'status' => 'active',
        'cancel_at_period_end' => false,
        'items' => ['data' => [['price' => ['id' => 'price_pro'], 'current_period_end' => 5000]]],
    ];

    $GLOBALS['stripeSubs'][$object['id']] = $object; // what a fresh GET from Stripe returns now

    return ['id' => $id, 'type' => $type, 'created' => $created, 'data' => ['object' => $object]];
}

$fetch = static fn (string $id): array => $GLOBALS['stripeSubs'][$id] ?? [];

echo "Plans\n";
$plans = Plans::parse('pro=price_abc, team=price_def,bad,=price_x,Evil=price_y,pro2=notaprice');
check('maps price ids to plan keys', $plans->forPrice('price_abc') === 'pro' && $plans->forPrice('price_def') === 'team');
check('skips malformed entries', $plans->keys() === ['pro', 'team']);
check('a price we do not sell is unknown', $plans->forPrice('price_zzz') === Plans::UNKNOWN);
check('an empty setting is no plans', Plans::parse('')->keys() === []);

echo "Subscription events\n";
$store = freshStore();
$store->linkCustomer(7, 'cus_1');
$subs = new Subscriptions($store, Plans::parse('pro=price_pro'), $fetch);
check('a new subscription is applied', $subs->handleEvent(subEvent('evt_1', 'customer.subscription.created')) === 'applied');
check('the account now has the plan', Billing::planFor(7, $store) === 'pro');
$active = Billing::subscriptionFor(7, $store);
check('with its details', $active['status'] === 'active' && $active['current_period_end'] === 5000 && $active['cancel_at_period_end'] === false);
check('another account stays free', Billing::planFor(8, $store) === Plans::FREE);
check('a redelivered event does nothing', $subs->handleEvent(subEvent('evt_1', 'customer.subscription.created')) === 'duplicate');
check('an older event is not applied over a newer one', $subs->handleEvent(subEvent('evt_0', 'customer.subscription.updated', ['status' => 'canceled'], 500)) === 'stale'
    && Billing::planFor(7, $store) === 'pro');
check('a newer event is applied', $subs->handleEvent(subEvent('evt_2', 'customer.subscription.updated', ['cancel_at_period_end' => true], 2000)) === 'applied'
    && Billing::subscriptionFor(7, $store)['cancel_at_period_end'] === true);
check('past_due still has the plan', $subs->handleEvent(subEvent('evt_3', 'customer.subscription.updated', ['status' => 'past_due'], 3000)) === 'applied'
    && Billing::planFor(7, $store) === 'pro');
check('canceled ends it', $subs->handleEvent(subEvent('evt_4', 'customer.subscription.deleted', ['status' => 'canceled'], 4000)) === 'applied'
    && Billing::planFor(7, $store) === Plans::FREE && Billing::subscriptionFor(7, $store) === null);
check('the period on the subscription itself (older API versions) is read', $subs->handleEvent(subEvent('evt_5', 'customer.subscription.created',
    ['id' => 'sub_2', 'items' => ['data' => [['price' => ['id' => 'price_pro']]]], 'current_period_end' => 9000], 5000)) === 'applied'
    && Billing::subscriptionFor(7, $store)['current_period_end'] === 9000);
check('a price we do not sell is recorded as unknown', $subs->handleEvent(subEvent('evt_6', 'customer.subscription.created',
    ['id' => 'sub_3', 'items' => ['data' => [['price' => ['id' => 'price_other']]]]], 6000)) === 'applied'
    && Billing::planFor(7, $store) === Plans::UNKNOWN);

echo "Unknown customers and other events\n";
$store2 = freshStore();
$subs2 = new Subscriptions($store2, Plans::parse('pro=price_pro'), $fetch);
check('a customer we do not know is not applied', $subs2->handleEvent(subEvent('evt_a', 'customer.subscription.created', ['customer' => 'cus_9'])) === 'unknown-customer');
check('metadata never links a customer to an account', $subs2->handleEvent(subEvent('evt_b', 'customer.subscription.created',
    ['customer' => 'cus_9', 'id' => 'sub_9', 'metadata' => ['user_id' => '12']], 2000)) === 'unknown-customer'
    && Billing::planFor(12, $store2) === Plans::FREE && $store2->userForCustomer('cus_9') === null);
$store2->linkCustomer(12, 'cus_9');
$forged = subEvent('evt_g', 'customer.subscription.created', ['customer' => 'cus_9', 'id' => 'sub_9', 'status' => 'active'], 2500);
$GLOBALS['stripeSubs']['sub_9']['status'] = 'canceled'; // Stripe's copy disagrees with the event body
check("the subscription is read from Stripe, not the event body", $subs2->handleEvent($forged) === 'applied' && Billing::planFor(12, $store2) === Plans::FREE);
check('other event types are ignored', $subs2->handleEvent(['id' => 'evt_d', 'type' => 'charge.succeeded', 'data' => ['object' => ['id' => 'ch_1']]]) === 'ignored');
check('a thin event with no object is ignored', $subs2->handleEvent(['id' => 'evt_e', 'type' => 'customer.subscription.updated', 'related_object' => ['id' => 'sub_1']]) === 'ignored');
check('a non-subscription id is ignored', $subs2->handleEvent(subEvent('evt_f', 'customer.subscription.updated', ['id' => 'xx_1'])) === 'ignored');

echo "Customers and account deletion\n";
$store3 = freshStore();
$store3->linkCustomer(3, 'cus_a');
$store3->linkCustomer(3, 'cus_b');
check('an account keeps its first customer', $store3->customerFor(3) === 'cus_a');
$store3->saveSubscription('sub_x', ['user_id' => 3, 'status' => 'active', 'plan' => 'pro', 'price_id' => 'price_pro', 'current_period_end' => null, 'cancel_at_period_end' => false], 1);
$store3->linkCustomer(4, 'cus_c');
$store3->deleteFor(3);
check('deleting an account removes only its rows', $store3->activeFor(3) === null && $store3->customerFor(3) === null && $store3->customerFor(4) === 'cus_c');

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
