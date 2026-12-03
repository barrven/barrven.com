-- Final Showdown lobby: a room starts in a lobby where people can join, and
-- the host starts voting to lock it (no more joiners, rankings now accepted).
ALTER TABLE showdowns ADD COLUMN voting_started INTEGER NOT NULL DEFAULT 0;

-- Showdowns already running when this was added were already accepting votes
UPDATE showdowns SET voting_started = 1;
