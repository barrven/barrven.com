-- Every question the generator has served, what visitors thought of it, and a graph
-- of questions that ask the same or a related thing (decisions.md D27).
--
-- Questions belong to a course and go with it (ON DELETE CASCADE): a deleted course
-- frees its slug, and its old questions must not turn up under a new course.

CREATE TABLE questions (
    question_id     INTEGER PRIMARY KEY AUTOINCREMENT,
    course_id       INTEGER NOT NULL REFERENCES courses(course_id) ON DELETE CASCADE,
    lesson          TEXT    NOT NULL,             -- lesson slug; kept if the lesson is later renamed
    lesson_title    TEXT    NOT NULL,
    question_key    TEXT    NOT NULL,             -- hash of the normalised wording, options and answer
    question_text   TEXT    NOT NULL,
    options         TEXT    NOT NULL,             -- JSON list of {id, optionText}, as first served
    correct_option  INTEGER NOT NULL,             -- the id of the right one
    explanation     TEXT    NOT NULL,
    times_served    INTEGER NOT NULL DEFAULT 1,
    first_served_at INTEGER NOT NULL,
    last_served_at  INTEGER NOT NULL,
    compared        INTEGER NOT NULL DEFAULT 0,   -- 1 once the model has compared its meaning with others
    compare_tries   INTEGER NOT NULL DEFAULT 0,
    compare_at      INTEGER NOT NULL DEFAULT 0,   -- when the last try started
    UNIQUE (course_id, lesson, question_key)
);

-- The graph: an undirected edge per pair, stored once with question_a < question_b.
CREATE TABLE question_links (
    question_a INTEGER NOT NULL REFERENCES questions(question_id) ON DELETE CASCADE,
    question_b INTEGER NOT NULL REFERENCES questions(question_id) ON DELETE CASCADE,
    kind       TEXT    NOT NULL CHECK (kind IN ('same', 'related')),
    source     TEXT    NOT NULL CHECK (source IN ('words', 'model')),
    score      REAL    NOT NULL,                  -- word similarity, 0 to 1
    created_at INTEGER NOT NULL,
    PRIMARY KEY (question_a, question_b),
    CHECK (question_a < question_b)
);
CREATE INDEX idx_question_links_b ON question_links (question_b);

-- One row per question and browser session. voter is a random value kept in the session,
-- so it identifies nobody and can't be linked to an account or to the visitor stats.
CREATE TABLE question_votes (
    question_id INTEGER NOT NULL REFERENCES questions(question_id) ON DELETE CASCADE,
    voter       TEXT    NOT NULL,
    rating      TEXT    CHECK (rating IN ('up', 'down')),
    flagged     INTEGER NOT NULL DEFAULT 0,
    updated_at  INTEGER NOT NULL,
    PRIMARY KEY (question_id, voter)
);

CREATE TABLE question_comments (
    comment_id  INTEGER PRIMARY KEY AUTOINCREMENT,
    question_id INTEGER NOT NULL REFERENCES questions(question_id) ON DELETE CASCADE,
    user_id     INTEGER NOT NULL,                 -- site account; erased with it
    username    TEXT    NOT NULL,
    body        TEXT    NOT NULL,
    created_at  INTEGER NOT NULL
);
CREATE INDEX idx_question_comments_question ON question_comments (question_id, comment_id);
CREATE INDEX idx_question_comments_user ON question_comments (user_id, created_at);

-- Word index used to find candidates for the graph (stemmed, so "stores" finds "storing").
CREATE VIRTUAL TABLE question_search USING fts5(body, tokenize = 'porter unicode61');
CREATE TRIGGER questions_search_delete AFTER DELETE ON questions BEGIN
    DELETE FROM question_search WHERE rowid = old.question_id;
END;
