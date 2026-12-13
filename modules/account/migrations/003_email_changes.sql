-- An email change waiting for the code sent to the NEW address. The address on the
-- account changes only when the right code is entered. One pending change per
-- account; only a SHA-256 of the code is stored.
CREATE TABLE IF NOT EXISTS email_changes (
    user_id    INTEGER PRIMARY KEY,
    new_email  TEXT NOT NULL,
    code_hash  TEXT NOT NULL,
    attempts   INTEGER NOT NULL DEFAULT 0,
    sent_at    INTEGER NOT NULL,
    expires_at INTEGER NOT NULL,

    FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE
);
