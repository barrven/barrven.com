# Donations (Stripe)

`/donate` takes a one-time or monthly gift through **Stripe-hosted Checkout**. The site never sees
card data and loads no Stripe script. The module talks to Stripe's REST API with curl (no SDK).

## Flow

1. The page's script POSTs `{amount, frequency, request_id}` to `POST /donate/checkout`.
2. `Donations::start()` validates ($1 to $500, CAD), saves a `donations` row **first**, then creates a
   Checkout Session (idempotency key `donate-<token>`, built only from the row so a retry resends the
   same request) and returns its URL. The script navigates there. Without JS the form posts and gets a
   page with a "Continue to Stripe" link (the CSP's `form-action 'self'` blocks a redirect from a form).
3. Stripe sends the donor to `/donate/thanks?t=<token>`. That page shows the status from the database and,
   if still pending, asks Stripe directly (`Donations::reconcile()`).
4. Stripe calls `POST /donate/webhook`. The signature is verified on the raw body (`Signature`), the object
   is fetched fresh from Stripe, and the event is recorded and applied in one transaction
   (`Donations::handleEvent()`): duplicates do nothing, a failure returns 500 so Stripe retries, and only a
   pending donation can change (compare-and-set), so an old event can't undo a final state.

Events to subscribe the endpoint to: `checkout.session.completed`, `checkout.session.expired`,
`checkout.session.async_payment_succeeded`, `checkout.session.async_payment_failed`,
`customer.subscription.updated`, `customer.subscription.deleted`.

Managed Payments is switched off per session (`managed_payments[enabled]=false`): it is for digital
goods and needs product tax codes, and a Stripe account may have it on by default.

## Environment (`.env`)

| Variable | Meaning |
| --- | --- |
| `STRIPE_SECRET_KEY` | `sk_test_...` locally, `sk_live_...` on the server. Without it `/donate` says donations are unavailable. |
| `STRIPE_PUBLISHABLE_KEY` | Not used by the redirect flow; kept for a future embedded form. |
| `STRIPE_WEBHOOK_SECRET` | `whsec_...` of the webhook endpoint. Without it the webhook answers 503. |

## Local testing

```
stripe listen --forward-to localhost:8000/donate/webhook   # prints the whsec_ for .env
```

Use Stripe's test cards (`4242 4242 4242 4242`) on the hosted page.

## Going live

1. In the Dashboard (live mode) add an endpoint `https://barrven.com/donate/webhook` with the events above.
2. Put the live `sk_live_...` key and that endpoint's `whsec_...` in the server's `.env`.
3. Turn on the customer portal's login link (Dashboard > Settings > Billing > Customer portal) so monthly
   donors can cancel; the receipt email links to it. Donors don't have site accounts.

## Data

`storage/db/donate.sqlite` (covered by the backup script, which snapshots `db/*.sqlite`): `donations`
(amount, mode, status, a random token, Stripe ids, subscription status; no name, email or card data),
`webhook_events` (ids already applied) and `donate_requests` (hashed IP, pruned after an hour).

Tests: `php modules/donate/tests/run.php`.

## Viewing donations

`/admin/donations` (admin sign-in, owner role) shows received totals per currency, active monthly
gifts, pending and expired counts, and the newest 200 donations with filters for status and type.
It is read-only: refunds and cancelling a monthly gift are done in the Stripe Dashboard, and the
page's rows come from our own `donations` table (no donor names or emails are stored).
