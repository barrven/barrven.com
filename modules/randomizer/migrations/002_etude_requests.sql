-- One row per etude a signed-in account asked for, kept for a day, so EtudeLimiter can cap how many each
-- account (and everyone together) may ask for: every etude is a paid LLM call. user_id is the site account id.
CREATE TABLE IF NOT EXISTS etude_requests (
    id         INTEGER PRIMARY KEY,
    user_id    INTEGER NOT NULL,
    created_at INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS etude_requests_user ON etude_requests (user_id, created_at);
CREATE INDEX IF NOT EXISTS etude_requests_time ON etude_requests (created_at);
