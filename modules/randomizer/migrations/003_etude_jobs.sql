-- Each etude a signed-in account asked for, kept until it has been fetched or for a day at most. The page names
-- the job (a random id) when it asks, so if its connection drops while the model writes (a phone locking its
-- screen, Cloudflare's 100 s limit) it can fetch the finished etude afterwards with GET /randomizer/etude/{id}.
-- status: pending | done | failed. result is the JSON the page shows; error is a message safe to show.
CREATE TABLE IF NOT EXISTS etude_jobs (
    id         TEXT PRIMARY KEY,
    user_id    INTEGER NOT NULL,
    status     TEXT NOT NULL DEFAULT 'pending',
    result     TEXT,
    error      TEXT,
    created_at INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS etude_jobs_user ON etude_jobs (user_id);
CREATE INDEX IF NOT EXISTS etude_jobs_time ON etude_jobs (created_at);
