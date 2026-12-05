-- Admin accounts. Created only from the command line (modules/admin/bin/create-admin.php),
-- never through a public form. Every admin has two-factor (TOTP) from the moment they exist.

CREATE TABLE IF NOT EXISTS admins (
    admin_id       INTEGER PRIMARY KEY AUTOINCREMENT,
    username       TEXT NOT NULL COLLATE NOCASE UNIQUE,
    email          TEXT NOT NULL,
    password_hash  TEXT NOT NULL,
    role           TEXT NOT NULL DEFAULT 'owner',
    totp_secret    TEXT NOT NULL,
    totp_last_step INTEGER NOT NULL DEFAULT 0,   -- newest accepted 30s step; stops code replay
    failed_logins  INTEGER NOT NULL DEFAULT 0,
    locked_until   INTEGER NOT NULL DEFAULT 0,
    disabled       INTEGER NOT NULL DEFAULT 0,
    created_at     INTEGER NOT NULL,
    last_login_at  INTEGER
);

-- Who did what, from where. Kept even if the admin is later deleted.
CREATE TABLE IF NOT EXISTS admin_audit (
    audit_id   INTEGER PRIMARY KEY AUTOINCREMENT,
    admin_id   INTEGER,
    username   TEXT NOT NULL DEFAULT '',
    action     TEXT NOT NULL,
    target     TEXT NOT NULL DEFAULT '',
    ip         TEXT NOT NULL DEFAULT '',
    created_at INTEGER NOT NULL
);

CREATE INDEX IF NOT EXISTS admin_audit_created ON admin_audit(created_at DESC);
