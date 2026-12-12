-- What the Scale Randomizer keeps for a signed-in site account: one row per account holding its saved
-- settings (progress, problem flags, builder choices, presets, ...) as a JSON object of named strings,
-- the same strings the page otherwise keeps in the browser's localStorage. user_id is the site account id.
CREATE TABLE IF NOT EXISTS states (
    user_id    INTEGER PRIMARY KEY,
    data       TEXT NOT NULL DEFAULT '{}',
    updated_at INTEGER NOT NULL
);
