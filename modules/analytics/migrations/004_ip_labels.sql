-- Labels and manual exclusions for IP addresses, set by the owner at /admin/ips
-- (Modules\Analytics\IpLabels). An excluded IP's new views are never recorded,
-- with or without consent (Collector), and its stored views (only visitors who
-- accepted cookies keep an IP) are left out of every report through counted_views,
-- so removing the exclusion brings those back.
CREATE TABLE IF NOT EXISTS ip_labels (
    ip         TEXT    PRIMARY KEY,              -- canonical form (inet_ntop), as ClientIp gives it
    label      TEXT    NOT NULL DEFAULT '',      -- at most 60 characters
    excluded   INTEGER NOT NULL DEFAULT 0,       -- 1: left out of the stats
    updated_at INTEGER NOT NULL
);

-- Every view the reports count: all of them except stored views from an excluded IP.
CREATE VIEW IF NOT EXISTS counted_views AS
    SELECT * FROM views WHERE ip IS NULL OR ip NOT IN (SELECT ip FROM ip_labels WHERE excluded = 1);
