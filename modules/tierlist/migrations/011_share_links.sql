-- Share link: anyone with /tierlist/shared/<share_token> can view the list, without signing in.
-- NULL = not shared. Turning sharing off clears it, so the old link stops working for good.
ALTER TABLE lists ADD COLUMN share_token CHAR(32);

CREATE UNIQUE INDEX IF NOT EXISTS lists_share_token ON lists(share_token) WHERE share_token IS NOT NULL;
