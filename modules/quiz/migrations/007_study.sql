-- A reader's bookmarks and notes (docs/decisions.md D31). user_id is the site account; both are erased with it.
-- Lessons are named by slug, not id: saving a course replaces its lesson rows.

CREATE TABLE lesson_bookmarks (
    bookmark_id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id     INTEGER NOT NULL,
    course_id   INTEGER NOT NULL REFERENCES courses(course_id) ON DELETE CASCADE,
    lesson_slug TEXT    NOT NULL,
    created_at  INTEGER NOT NULL,
    UNIQUE (user_id, course_id, lesson_slug)
);
CREATE INDEX idx_lesson_bookmarks_course ON lesson_bookmarks (course_id);

-- A note is the reader's own writing, so it outlives the course it is about: the titles are kept with it.
CREATE TABLE lesson_notes (
    note_id      INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id      INTEGER NOT NULL,
    course_id    INTEGER REFERENCES courses(course_id) ON DELETE SET NULL,
    course_title TEXT    NOT NULL,
    lesson_slug  TEXT    NOT NULL,
    lesson_title TEXT    NOT NULL,
    part         TEXT    NOT NULL DEFAULT '',   -- the heading it is under; '' for the whole lesson
    body         TEXT    NOT NULL,
    updated_at   INTEGER NOT NULL,
    UNIQUE (user_id, course_id, lesson_slug, part)
);
CREATE INDEX idx_lesson_notes_course ON lesson_notes (course_id);
