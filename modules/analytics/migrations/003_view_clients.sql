-- Per-network cap on page views (Store::MAX_VIEWS_PER_CLIENT). "client" is an HMAC of the
-- IP address alone with the same daily salt as anonymous visitors, so it can't be reversed
-- or linked across days, and rows are deleted after a day. The per-visitor cap alone could
-- be dodged by sending a new visitor cookie with every view.
CREATE TABLE IF NOT EXISTS view_clients (
    client TEXT    NOT NULL,
    ts     INTEGER NOT NULL
);

CREATE INDEX IF NOT EXISTS view_clients_client ON view_clients(client, ts);
