# Billing (subscriptions): groundwork

Nothing in the UI sells a subscription yet. This module is the part that has to exist first:
a place to keep what Stripe says about each account's subscription, and one function the rest of
the site calls to ask what an account may use.

## What exists

- `billing.sqlite` (`migrations/001_billing.sql`): `customers` (site account to Stripe customer),
  `subscriptions` (one row per Stripe subscription: status, our plan key, period end,
  cancel-at-period-end) and `events` (webhook events already applied).
- `Modules\Billing\Billing::planFor($userId)` returns `'free'` or a plan key; `subscriptionFor()` returns
  the details. Other modules call these and never read the database. Any error reads as free.
- `POST /billing/webhook` (`BillingController`, in `Core\Security::CSRF_EXEMPT`) verifies the Stripe
  signature (the same check as the donation webhook, `Modules\Donate\Signature`) and applies
  `customer.subscription.created|updated|deleted` (`Subscriptions::handleEvent()`). Events are applied once
  (by event id), never over a newer picture of the same subscription (by Stripe's `created`), and an event for a
  customer we don't know yet is left for Stripe to retry.
- Account deletion (`Account\AccountDeleter`) removes the account's rows here, and is refused while the
  account has an entitled subscription (`active`, `trialing`, `past_due`).

## Settings (`.env`)

```
STRIPE_BILLING_WEBHOOK_SECRET=whsec_...        # the billing endpoint's own signing secret
BILLING_PLANS=pro=price_123,team=price_456     # plan key = Stripe price id; test and live differ
```

In the Stripe Dashboard (test mode first), add an endpoint `https://barrven.com/billing/webhook` for the three
`customer.subscription.*` events, and put its signing secret in `.env`. It is a separate endpoint from the
donation one, so it has its own secret. Use "snapshot" events (the default): a thin event carries no
subscription to read and is ignored.

## Still to build (later)

1. Create the Stripe customer for an account and link it (`Store::linkCustomer`) before creating a Checkout
   Session in `subscription` mode for that customer, from a plans page. The webhook applies a subscription
   only to a customer linked this way: it fetches the subscription from Stripe and never reads an account
   id from metadata, so a subscription made in the Dashboard or by another integration can't grant a plan.
2. The account page: show the plan, and a Customer Portal link to change or cancel it.
3. Gate features with `Billing::planFor()`.
4. Update the privacy policy when this starts collecting payments for subscriptions.

Tests: `php modules/billing/tests/run.php`.
