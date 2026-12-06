-- Courses, sections and lessons (decisions.md D14). Built-in courses are loaded
-- from data/seed/<slug>.json by bin/import-course.php; nothing else writes here yet.
--
-- owner_id is NULL for built-in courses. It is a placeholder for user-made
-- courses, which need accounts first (plan.md); no code reads it yet.
-- Lesson positions count across the whole course (1..n), so the numbers shown
-- in the UI match the original course; section positions are 1..n too.

CREATE TABLE IF NOT EXISTS courses (
    course_id   INTEGER PRIMARY KEY AUTOINCREMENT,
    slug        TEXT    NOT NULL UNIQUE,
    title       TEXT    NOT NULL,
    description TEXT    NOT NULL DEFAULT '',
    owner_id    INTEGER,                         -- NULL = built-in course
    status      TEXT    NOT NULL DEFAULT 'draft',   -- draft | processing | review | published | failed
    visibility  TEXT    NOT NULL DEFAULT 'private', -- private | public
    created_at  INTEGER NOT NULL,
    updated_at  INTEGER NOT NULL
);

CREATE TABLE IF NOT EXISTS sections (
    section_id  INTEGER PRIMARY KEY AUTOINCREMENT,
    course_id   INTEGER NOT NULL REFERENCES courses(course_id) ON DELETE CASCADE,
    position    INTEGER NOT NULL,
    title       TEXT    NOT NULL,
    description TEXT    NOT NULL DEFAULT ''
);

CREATE TABLE IF NOT EXISTS lessons (
    lesson_id    INTEGER PRIMARY KEY AUTOINCREMENT,
    course_id    INTEGER NOT NULL REFERENCES courses(course_id) ON DELETE CASCADE,
    section_id   INTEGER NOT NULL REFERENCES sections(section_id) ON DELETE CASCADE,
    position     INTEGER NOT NULL,
    slug         TEXT    NOT NULL,
    title        TEXT    NOT NULL,
    content      TEXT    NOT NULL,
    content_hash TEXT    NOT NULL,
    UNIQUE (course_id, slug)
);

CREATE INDEX IF NOT EXISTS idx_sections_course ON sections (course_id, position);
CREATE INDEX IF NOT EXISTS idx_lessons_section ON lessons (section_id, position);
