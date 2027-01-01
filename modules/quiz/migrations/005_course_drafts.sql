-- Courses an AI model writes for a signed-in user (decisions.md D29). A draft lives here until
-- its owner publishes it; then it becomes an ordinary course and the draft is deleted.

CREATE TABLE course_drafts (
    draft_id    INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id     INTEGER NOT NULL,                 -- site account; erased with it
    topic       TEXT    NOT NULL,
    level       TEXT    NOT NULL,
    size        TEXT    NOT NULL,
    title       TEXT    NOT NULL DEFAULT '',
    description TEXT    NOT NULL DEFAULT '',
    outline     TEXT,                             -- JSON sections; NULL until the model has planned it
    started_at  INTEGER,                          -- set while the outline is being planned
    error       TEXT,
    created_at  INTEGER NOT NULL,
    updated_at  INTEGER NOT NULL
);
CREATE INDEX idx_course_drafts_user ON course_drafts (user_id, updated_at);

-- Exists once the owner has approved the outline.
CREATE TABLE draft_lessons (
    draft_id   INTEGER NOT NULL REFERENCES course_drafts(draft_id) ON DELETE CASCADE,
    position   INTEGER NOT NULL,                  -- 1..n across the course
    section    TEXT    NOT NULL,
    section_no INTEGER NOT NULL,
    title      TEXT    NOT NULL,
    covers     TEXT    NOT NULL DEFAULT '',
    content    TEXT,                              -- NULL until written
    started_at INTEGER,                           -- set while it is being written
    error      TEXT,
    PRIMARY KEY (draft_id, position)
);

-- One row per paid model call, for the daily limits. Deleted after a day.
CREATE TABLE course_writes (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id    INTEGER NOT NULL,
    kind       TEXT    NOT NULL CHECK (kind IN ('outline', 'lesson')),
    created_at INTEGER NOT NULL
);
CREATE INDEX idx_course_writes_time ON course_writes (kind, created_at);

-- Shown as "Written by AI" on the course and its lessons.
ALTER TABLE courses ADD COLUMN ai_written INTEGER NOT NULL DEFAULT 0;
