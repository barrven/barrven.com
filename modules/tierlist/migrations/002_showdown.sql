-- Final Showdown: a room opened from a list to rank its S-tier items.
-- While a showdown is open the list is locked against edits. Deleting a list
-- (or cancelling a showdown) cascades through all of these tables.

CREATE TABLE IF NOT EXISTS showdowns (
    showdown_id INTEGER PRIMARY KEY AUTOINCREMENT,
    list_id     INTEGER NOT NULL,
    room_code   CHAR(6) NOT NULL UNIQUE,
    status      VARCHAR(10) NOT NULL DEFAULT 'open',   -- 'open' | 'closed'
    created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    FOREIGN KEY (list_id) REFERENCES lists(list_id) ON DELETE CASCADE
);

-- At most one open showdown per list
CREATE UNIQUE INDEX IF NOT EXISTS one_open_showdown_per_list
    ON showdowns(list_id) WHERE status = 'open';

-- Snapshot of the S-tier items at the start. points/final_rank are filled in on close.
CREATE TABLE IF NOT EXISTS showdown_items (
    showdown_id INTEGER NOT NULL,
    file_name   VARCHAR(100) NOT NULL,
    position    INTEGER NOT NULL,
    points      INTEGER,
    final_rank  INTEGER,

    PRIMARY KEY (showdown_id, file_name),
    FOREIGN KEY (showdown_id) REFERENCES showdowns(showdown_id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS showdown_voters (
    voter_id     INTEGER PRIMARY KEY AUTOINCREMENT,
    showdown_id  INTEGER NOT NULL,
    voter_name   VARCHAR(30) NOT NULL,
    submitted_at TIMESTAMP,

    FOREIGN KEY (showdown_id) REFERENCES showdowns(showdown_id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS showdown_rankings (
    voter_id  INTEGER NOT NULL,
    file_name VARCHAR(100) NOT NULL,
    position  INTEGER NOT NULL,   -- 1 = favourite

    PRIMARY KEY (voter_id, file_name),
    FOREIGN KEY (voter_id) REFERENCES showdown_voters(voter_id) ON DELETE CASCADE
);
