-- Site accounts, shared by the modules that need a sign-in (tier list, quiz).
-- The accounts that used to live in tierlist.sqlite are copied in once, with
-- the same user_id, by Store::importLegacyUsers(); the tier list's lists and
-- uploads are keyed by that id.

CREATE TABLE IF NOT EXISTS users (
    user_id           INTEGER PRIMARY KEY AUTOINCREMENT,
    username          TEXT NOT NULL UNIQUE,      -- looked up case-insensitively
    email             TEXT,                      -- lower case; NULL only on a legacy username-only account
    password_hash     TEXT,                      -- NULL only on a legacy username-only account: it can't log in and sign-up can't claim it, so its name stays taken
    email_verified_at TEXT,                      -- NULL for accounts made before sign-up codes existed
    session_version   INTEGER NOT NULL DEFAULT 0, -- a password reset bumps it, which signs the account out everywhere
    failed_logins     INTEGER NOT NULL DEFAULT 0,
    locked_until      INTEGER NOT NULL DEFAULT 0,
    created_at        TEXT DEFAULT CURRENT_TIMESTAMP
);

CREATE UNIQUE INDEX IF NOT EXISTS users_email_unique ON users(email) WHERE email IS NOT NULL;

-- A sign-up waiting for the emailed code. The account is created only when the
-- right code is entered. Only a SHA-256 of the code is stored.
CREATE TABLE IF NOT EXISTS signups (
    signup_id     INTEGER PRIMARY KEY AUTOINCREMENT,
    username      TEXT NOT NULL,
    email         TEXT NOT NULL,
    password_hash TEXT NOT NULL,
    code_hash     TEXT NOT NULL,
    attempts      INTEGER NOT NULL DEFAULT 0,    -- wrong codes entered for the current code
    sends         INTEGER NOT NULL DEFAULT 1,    -- codes emailed for this sign-up
    sent_at       INTEGER NOT NULL,
    expires_at    INTEGER NOT NULL
);

CREATE INDEX IF NOT EXISTS signups_email ON signups(email);

-- Only a SHA-256 of the emailed token is stored.
CREATE TABLE IF NOT EXISTS password_resets (
    token_hash TEXT PRIMARY KEY,
    user_id    INTEGER NOT NULL,
    expires_at INTEGER NOT NULL,
    created_at INTEGER NOT NULL,

    FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE
);

-- One-time data imports that have run (name => when).
CREATE TABLE IF NOT EXISTS imports (
    name    TEXT PRIMARY KEY,
    done_at INTEGER NOT NULL
);
