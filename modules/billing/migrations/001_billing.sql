-- Subscriptions, groundwork only: nothing in the UI creates one yet. The Stripe webhook
-- (POST /billing/webhook) keeps these tables in step with Stripe, and other modules ask
-- Billing::planFor($userId) what an account is entitled to. user_id is the site account id.

-- The Stripe customer that belongs to a site account (created when the first checkout is made).
CREATE TABLE IF NOT EXISTS customers (
    user_id            INTEGER PRIMARY KEY,
    stripe_customer_id TEXT NOT NULL UNIQUE,
    created_at         INTEGER NOT NULL
);

-- One row per Stripe subscription, as of the newest event we applied (event_at = Stripe's `created`).
CREATE TABLE IF NOT EXISTS subscriptions (
    stripe_subscription_id TEXT PRIMARY KEY,
    user_id                INTEGER NOT NULL,
    status                 TEXT NOT NULL,             -- Stripe's: active, trialing, past_due, canceled, ...
    plan                   TEXT NOT NULL,             -- our plan key (Plans), not Stripe's price id
    price_id               TEXT NOT NULL DEFAULT '',
    current_period_end     INTEGER,
    cancel_at_period_end   INTEGER NOT NULL DEFAULT 0,
    event_at               INTEGER NOT NULL,
    updated_at             INTEGER NOT NULL
);

CREATE INDEX IF NOT EXISTS subscriptions_user ON subscriptions(user_id);

-- Webhook events already applied, so a redelivery does nothing twice.
CREATE TABLE IF NOT EXISTS events (
    event_id    TEXT PRIMARY KEY,
    received_at INTEGER NOT NULL
);
