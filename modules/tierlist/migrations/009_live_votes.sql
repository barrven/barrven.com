-- Group votes run live: the whole room votes on one item at a time.
ALTER TABLE showdowns ADD COLUMN current_position INTEGER NOT NULL DEFAULT 1;   -- showdown_items.position on show
ALTER TABLE showdown_items ADD COLUMN locked INTEGER NOT NULL DEFAULT 0;        -- 1 = voting on this item has closed
ALTER TABLE showdown_voters ADD COLUMN last_seen INTEGER NOT NULL DEFAULT 0;    -- Unix time their page last checked in
