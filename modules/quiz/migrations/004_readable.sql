-- Whether a course's lesson text may be read on its study pages (decisions.md D28).
-- User-made courses: yes. Built-in ones: only when the seed file says "readable": true,
-- so a course whose text we may not publish stays quiz-only by default.

ALTER TABLE courses ADD COLUMN readable INTEGER NOT NULL DEFAULT 1;
UPDATE courses SET readable = 0 WHERE owner_id IS NULL;
