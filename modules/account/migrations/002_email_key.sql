-- email_key: the address with the tricks that reach the same inbox removed
-- (see Store::emailKey()), so "me+1@gmail.com" and "m.e@gmail.com" can't open
-- a second account next to "me@gmail.com". Filled by Store::fillEmailKeys(),
-- not here: if two old accounts already share a key, the older one keeps it
-- and the later one is left NULL instead of failing the migration.
ALTER TABLE users ADD COLUMN email_key TEXT;

CREATE UNIQUE INDEX IF NOT EXISTS users_email_key_unique ON users(email_key) WHERE email_key IS NOT NULL;
