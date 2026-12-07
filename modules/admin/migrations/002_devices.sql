-- Remembered devices: "Remember this device" at sign-in keeps an admin signed in on that
-- browser for 90 days. Only a SHA-256 of the cookie token is stored, so a copy of this
-- database can't be used to sign in. Forgetting a device (or resetting the admin's
-- credentials) deletes its row, and the cookie stops working at once.

CREATE TABLE IF NOT EXISTS admin_devices (
    device_id    INTEGER PRIMARY KEY AUTOINCREMENT,
    admin_id     INTEGER NOT NULL,
    token_hash   TEXT NOT NULL UNIQUE,
    label        TEXT NOT NULL DEFAULT '',      -- e.g. "Firefox on Linux"; the raw user agent is not kept
    ip           TEXT NOT NULL DEFAULT '',      -- where it was remembered from
    created_at   INTEGER NOT NULL,
    last_used_at INTEGER NOT NULL,
    expires_at   INTEGER NOT NULL,              -- fixed 90 days from created_at, never extended

    FOREIGN KEY (admin_id) REFERENCES admins(admin_id) ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS admin_devices_admin ON admin_devices(admin_id);
