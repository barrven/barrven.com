-- One row per donation attempt, created BEFORE Stripe is called. No card data and
-- no donor details are kept here (Stripe holds those); only what the site needs.

CREATE TABLE IF NOT EXISTS donations (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    token           TEXT    NOT NULL UNIQUE,     -- unguessable; the only handle a donor gets (thank-you page, Stripe reference)
    request_key     TEXT    NOT NULL UNIQUE,     -- client's request id: repeating a request returns the original result
    mode            TEXT    NOT NULL,            -- 'payment' (one-time) or 'subscription' (monthly)
    amount          INTEGER NOT NULL,            -- smallest currency unit (cents)
    currency        TEXT    NOT NULL,
    status          TEXT    NOT NULL DEFAULT 'pending',   -- pending | completed | expired | failed
    session_id      TEXT    UNIQUE,              -- Stripe Checkout Session id (cs_...)
    checkout_url    TEXT,
    subscription_id TEXT,                        -- sub_... for monthly gifts
    subscription_status TEXT,                    -- Stripe's own status, e.g. active, canceled
    created_at      INTEGER NOT NULL,
    completed_at    INTEGER
);

CREATE INDEX IF NOT EXISTS donations_subscription ON donations (subscription_id);

-- Stripe event ids already applied, so a duplicate delivery changes nothing.
CREATE TABLE IF NOT EXISTS webhook_events (
    event_id     TEXT    PRIMARY KEY,
    type         TEXT    NOT NULL,
    processed_at INTEGER NOT NULL
);

-- Checkout-creation attempts per hashed IP, for the hourly cap.
CREATE TABLE IF NOT EXISTS donate_requests (
    ip_hash    TEXT    NOT NULL,
    created_at INTEGER NOT NULL
);

CREATE INDEX IF NOT EXISTS donate_requests_ip ON donate_requests (ip_hash, created_at);
