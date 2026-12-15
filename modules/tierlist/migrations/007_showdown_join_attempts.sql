-- Failed Final Showdown joins, per client, so room codes can't be guessed by brute force
-- (ShowdownStore::reserveJoin). Only a SHA-256 of the IP is stored; rows older than an
-- hour are deleted as new ones are written.
CREATE TABLE IF NOT EXISTS showdown_join_attempts (
    attempt_id INTEGER PRIMARY KEY AUTOINCREMENT,
    client     TEXT NOT NULL,
    created_at INTEGER NOT NULL
);

CREATE INDEX IF NOT EXISTS showdown_join_attempts_client ON showdown_join_attempts(client, created_at);
