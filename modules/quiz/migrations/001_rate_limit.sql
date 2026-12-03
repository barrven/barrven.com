-- One row per LLM question request, used for rate limiting (see RateLimiter.php).
-- client is a SHA-256 of the visitor's IP, so raw addresses are never stored.
-- Rows older than 24 hours are deleted on each attempt.

CREATE TABLE IF NOT EXISTS quiz_requests (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    client     TEXT    NOT NULL,
    created_at INTEGER NOT NULL
);

CREATE INDEX IF NOT EXISTS idx_quiz_requests_client_time ON quiz_requests (client, created_at);
CREATE INDEX IF NOT EXISTS idx_quiz_requests_time ON quiz_requests (created_at);
