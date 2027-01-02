-- Pictures found on Wikimedia Commons (docs/decisions.md D32).

-- Set on a picture that came from Commons: its file page's id there, its licence, and the words that found it.
ALTER TABLE lesson_images ADD COLUMN page_id INTEGER;
ALTER TABLE lesson_images ADD COLUMN license TEXT NOT NULL DEFAULT '';
ALTER TABLE lesson_images ADD COLUMN license_url TEXT NOT NULL DEFAULT '';
ALTER TABLE lesson_images ADD COLUMN query TEXT NOT NULL DEFAULT '';

-- One row per lesson that was looked at. By slug, because saving a course replaces its lesson rows.
CREATE TABLE picture_jobs (
    course_id    INTEGER NOT NULL REFERENCES courses(course_id) ON DELETE CASCADE,
    lesson       TEXT    NOT NULL,
    content_hash TEXT    NOT NULL,                -- the text the plan was made for
    plan         TEXT,                            -- JSON: what is decided so far, so a retry pays for nothing twice
    done_at      INTEGER,
    PRIMARY KEY (course_id, lesson)
);

-- Commons pictures the owner removed or replaced: never added to the course automatically again.
CREATE TABLE picture_rejects (
    course_id INTEGER NOT NULL REFERENCES courses(course_id) ON DELETE CASCADE,
    page_id   INTEGER NOT NULL,
    PRIMARY KEY (course_id, page_id)
);

-- For the daily limits. Deleted after a day.
CREATE TABLE picture_calls (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id    INTEGER NOT NULL,
    kind       TEXT    NOT NULL CHECK (kind IN ('lesson', 'search')),
    created_at INTEGER NOT NULL
);
CREATE INDEX idx_picture_calls_time ON picture_calls (kind, created_at);
