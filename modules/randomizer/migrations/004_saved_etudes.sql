-- Etudes a signed-in account chose to keep ("Save to my etudes"), until it deletes them or the account. Saved from
-- the account's own finished job (etude_jobs), never from MusicXML sent by the page, so only scores EtudeXml wrote
-- are stored. job_id stops one etude being saved twice. sections is the JSON list of the etude's section lines.
-- user_id is the site account id.
CREATE TABLE IF NOT EXISTS saved_etudes (
    id         INTEGER PRIMARY KEY,
    user_id    INTEGER NOT NULL,
    job_id     TEXT NOT NULL,
    title      TEXT NOT NULL,
    sections   TEXT NOT NULL,
    bass       TEXT NOT NULL,
    treble     TEXT NOT NULL,
    created_at INTEGER NOT NULL,
    UNIQUE (user_id, job_id)
);
CREATE INDEX IF NOT EXISTS saved_etudes_user ON saved_etudes (user_id, created_at);
