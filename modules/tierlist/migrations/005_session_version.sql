-- Signed-in browsers carry the user's session_version; a password reset bumps it,
-- which ends every other session for that account.

ALTER TABLE users ADD COLUMN session_version INTEGER NOT NULL DEFAULT 0;
