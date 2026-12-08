-- One API key per app. Only the SHA-256 of a key is stored; the key itself is
-- shown once, when it is created. A key is bound to one product.

CREATE TABLE IF NOT EXISTS feedback_keys (
    id           INTEGER PRIMARY KEY AUTOINCREMENT,
    label        TEXT    NOT NULL,
    product      TEXT    NOT NULL,
    key_hash     TEXT    NOT NULL UNIQUE,
    key_hint     TEXT    NOT NULL,          -- last 4 characters, to tell keys apart
    created_at   INTEGER NOT NULL,
    last_used_at INTEGER,
    revoked_at   INTEGER
);

ALTER TABLE feedback ADD COLUMN key_id INTEGER;

-- Rate-limit rows are now per IP ('ip') or per key ('key'); the global cap counts only 'ip'.
ALTER TABLE feedback_requests ADD COLUMN scope TEXT NOT NULL DEFAULT 'ip';
