-- Group vote: a room where everyone votes on which tier each item belongs in. It is a
-- showdowns row like a Final Showdown (same room codes, voters, join throttle and list
-- lock, and one_open_showdown_per_list still allows one open room of either kind).
ALTER TABLE showdowns ADD COLUMN kind VARCHAR(10) NOT NULL DEFAULT 'final';   -- 'final' | 'tiers'

-- Where a group vote placed the item; NULL while it is open, or when nobody voted on it.
ALTER TABLE showdown_items ADD COLUMN final_tier CHAR(1);

-- One row per voter and item answered. A NULL tier is a skip.
CREATE TABLE IF NOT EXISTS tier_votes (
    voter_id  INTEGER NOT NULL,
    file_name VARCHAR(100) NOT NULL,
    tier      CHAR(1),

    PRIMARY KEY (voter_id, file_name),
    FOREIGN KEY (voter_id) REFERENCES showdown_voters(voter_id) ON DELETE CASCADE
);
