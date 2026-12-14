-- username_key: the username in lower case (SQLite's lower(), the same ASCII folding as
-- COLLATE NOCASE), unique, so "Sam" and "sam" can't both be created even by two sign-ups
-- that finish at the same moment. users.username itself is unique only case-sensitively,
-- and SQLite can't change that in place. Filled by Store::fillUsernameKeys(), not here:
-- if two old accounts already differ only in case, the older one keeps the key and the
-- later one is left NULL instead of failing the migration.
ALTER TABLE users ADD COLUMN username_key TEXT;

CREATE UNIQUE INDEX IF NOT EXISTS users_username_key_unique ON users(username_key) WHERE username_key IS NOT NULL;
