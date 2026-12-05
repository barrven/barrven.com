-- One row per page view. Two kinds of visitor:
--  - consent = 1 (accepted cookies): "visitor" comes from the barrven_vid
--    cookie, so it is the same on every visit for 13 months, and the IP address
--    and user agent are kept (cleared after 13 months, Store::IP_RETAIN_DAYS).
--  - consent = 0 (rejected, or hasn't answered): "visitor" is a hash of IP +
--    user agent with a random salt that is replaced every day and then deleted,
--    so it counts unique visitors per day but can't be reversed or followed
--    across days. No IP or user agent is stored.
CREATE TABLE views (
    id          INTEGER PRIMARY KEY,
    view_key    TEXT    NOT NULL UNIQUE,          -- random id from the browser, for the time-on-page update
    visit_id    INTEGER,                          -- id of the first view of this visit (30 minutes without a view ends a visit)
    visitor     TEXT    NOT NULL,                 -- 16 hex: from the visitor cookie, or a daily-salted hash
    consent     INTEGER NOT NULL DEFAULT 0,       -- 1 if the visitor accepted cookies
    day         TEXT    NOT NULL,                 -- YYYY-MM-DD in the site's timezone
    hour        INTEGER NOT NULL,                 -- 0-23 in the site's timezone
    ts          INTEGER NOT NULL,                 -- unix time of the view
    updated_at  INTEGER NOT NULL,                 -- last beacon for this view (for "active now")
    path        TEXT    NOT NULL,
    referrer    TEXT    NOT NULL DEFAULT '',      -- external host only, e.g. "news.ycombinator.com"
    channel     TEXT    NOT NULL DEFAULT 'direct',-- direct | search | social | ai | referral | campaign
    utm_source  TEXT    NOT NULL DEFAULT '',
    utm_medium  TEXT    NOT NULL DEFAULT '',
    utm_campaign TEXT   NOT NULL DEFAULT '',
    country     TEXT    NOT NULL DEFAULT '',      -- ISO 3166 alpha-2 from Cloudflare, '' if unknown
    browser     TEXT    NOT NULL DEFAULT '',
    os          TEXT    NOT NULL DEFAULT '',
    device      TEXT    NOT NULL DEFAULT '',      -- desktop | mobile | tablet
    screen      INTEGER NOT NULL DEFAULT 0,       -- screen width in CSS pixels
    lang        TEXT    NOT NULL DEFAULT '',      -- primary browser language, e.g. "en"
    engaged_ms  INTEGER NOT NULL DEFAULT 0,       -- time the page was visible and in use
    scroll      INTEGER NOT NULL DEFAULT 0,       -- deepest scroll, percent of the page
    ip          TEXT,                             -- only with consent
    user_agent  TEXT                              -- only with consent
);

CREATE INDEX views_day ON views (day);
CREATE INDEX views_visitor ON views (visitor, ts);
CREATE INDEX views_ts ON views (ts);
CREATE INDEX views_updated ON views (updated_at);
CREATE INDEX views_visit ON views (visit_id);

-- Today's salt only (for visitors without consent); older ones are deleted when the day changes.
CREATE TABLE salts (
    day  TEXT PRIMARY KEY,
    salt TEXT NOT NULL                -- 64 hex characters
);

-- Latest <title> seen for each path, so the dashboard can show page names.
CREATE TABLE titles (
    path       TEXT PRIMARY KEY,
    title      TEXT    NOT NULL,
    updated_at INTEGER NOT NULL
);
