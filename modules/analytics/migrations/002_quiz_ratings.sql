-- Thumbs up/down on quiz questions, reported by the quiz (POST /quiz/{course}/{lesson}/rating,
-- Modules\Quiz\Controller::rating) and shown on the dashboard.
--
-- One row per visitor per question: the visitor's current rating. Changing it
-- updates the row, removing it deletes the row, so toggling never inflates the
-- counts. "visitor" is the same key as views.visitor: the cookie hash for people
-- who accepted cookies, otherwise the daily-salted hash, so without consent a
-- rating changed on another day counts as a new rater (as visitors count once
-- per day). No IP address or user agent is stored here.
CREATE TABLE quiz_ratings (
    id           INTEGER PRIMARY KEY,
    visitor      TEXT    NOT NULL,            -- 16 hex, as views.visitor
    consent      INTEGER NOT NULL DEFAULT 0,  -- 1 if the visitor accepted cookies
    day          TEXT    NOT NULL,            -- YYYY-MM-DD of the latest change, site timezone
    ts           INTEGER NOT NULL,            -- unix time of the latest change
    course       TEXT    NOT NULL,            -- quiz course slug
    lesson       TEXT    NOT NULL,            -- quiz lesson slug
    lesson_title TEXT    NOT NULL,            -- from the quiz's course data, for display
    question_key TEXT    NOT NULL,            -- 16 hex: hash of course, lesson and question
    question     TEXT    NOT NULL,            -- the question as the quiz served it (at most 300 characters)
    rating       TEXT    NOT NULL,            -- up | down
    UNIQUE (visitor, question_key)
);

CREATE INDEX quiz_ratings_day ON quiz_ratings (day);
CREATE INDEX quiz_ratings_question ON quiz_ratings (question_key);
