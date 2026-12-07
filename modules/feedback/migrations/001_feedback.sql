-- Feedback sent by other software through POST /api/feedback.
-- read_at NULL means unread in the admin portal.
-- ip_hash is a SHA-256 of the sender's IP, kept only for rate limiting (see RateLimiter.php).

CREATE TABLE IF NOT EXISTS feedback (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    product         TEXT    NOT NULL,
    version         TEXT    NOT NULL,
    client          TEXT    NOT NULL DEFAULT 'native',  -- native | web
    type            TEXT    NOT NULL DEFAULT 'other',   -- bug | idea | question | praise | other
    summary         TEXT    NOT NULL DEFAULT '',
    message         TEXT    NOT NULL,
    steps           TEXT    NOT NULL DEFAULT '',
    expected        TEXT    NOT NULL DEFAULT '',
    actual          TEXT    NOT NULL DEFAULT '',
    contact_email   TEXT,
    app_build       TEXT    NOT NULL DEFAULT '',
    platform        TEXT    NOT NULL DEFAULT '',
    os              TEXT    NOT NULL DEFAULT '',
    locale          TEXT    NOT NULL DEFAULT '',
    active_screen   TEXT    NOT NULL DEFAULT '',
    open_modules    TEXT    NOT NULL DEFAULT '[]',      -- JSON list of strings
    custom          TEXT    NOT NULL DEFAULT '{}',      -- JSON object of short strings
    schema_version  INTEGER NOT NULL DEFAULT 1,
    ip_hash         TEXT    NOT NULL,
    created_at      INTEGER NOT NULL,
    read_at         INTEGER,
    status          TEXT    NOT NULL DEFAULT 'new',     -- new | triaged | closed
    notes           TEXT    NOT NULL DEFAULT ''
);

CREATE INDEX IF NOT EXISTS idx_feedback_created ON feedback (created_at);
CREATE INDEX IF NOT EXISTS idx_feedback_product ON feedback (product, version);
CREATE INDEX IF NOT EXISTS idx_feedback_unread ON feedback (read_at);

CREATE TABLE IF NOT EXISTS feedback_attachments (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    feedback_id   INTEGER NOT NULL REFERENCES feedback (id) ON DELETE CASCADE,
    kind          TEXT    NOT NULL,                     -- screenshot | log
    original_name TEXT    NOT NULL,
    stored_name   TEXT    NOT NULL,
    mime          TEXT    NOT NULL,
    size          INTEGER NOT NULL
);

CREATE INDEX IF NOT EXISTS idx_feedback_attachments_fb ON feedback_attachments (feedback_id);

-- One row per accepted request, for rate limiting. Rows older than 24 hours are deleted.
CREATE TABLE IF NOT EXISTS feedback_requests (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    client     TEXT    NOT NULL,
    created_at INTEGER NOT NULL
);

CREATE INDEX IF NOT EXISTS idx_feedback_requests_client_time ON feedback_requests (client, created_at);

-- Small key/value state; 'reminder_sent' = 1 while an unread-reminder email is outstanding.
CREATE TABLE IF NOT EXISTS feedback_meta (
    key   TEXT PRIMARY KEY,
    value TEXT NOT NULL
);
