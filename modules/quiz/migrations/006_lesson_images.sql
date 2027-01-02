-- Pictures the owner adds to a course (docs/decisions.md D30). A lesson shows one where its text has
-- ![description](image/<id>). The files are in storage/uploads/quiz; CourseStore removes them with the course.
CREATE TABLE lesson_images (
    id         TEXT PRIMARY KEY,
    course_id  INTEGER NOT NULL REFERENCES courses(course_id) ON DELETE CASCADE,
    file       TEXT NOT NULL,
    width      INTEGER NOT NULL,
    height     INTEGER NOT NULL,
    alt        TEXT NOT NULL,
    caption    TEXT NOT NULL DEFAULT '',
    credit     TEXT NOT NULL DEFAULT '',
    source_url TEXT NOT NULL DEFAULT '',
    created_at INTEGER NOT NULL
);
CREATE INDEX lesson_images_course ON lesson_images(course_id);
