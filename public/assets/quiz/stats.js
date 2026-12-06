// Quiz stats kept in the browser's localStorage. Nothing is sent to the server.
//
// What is tracked:
//   quizzes   a "quiz" is one visit to a lesson page in which at least one
//             question was answered
//   answered  questions submitted      correct  of those, answered correctly
//   lessons   the same counts per lesson
//   questions only the questions the user rated (thumbs up/down) or flagged for
//             review, with enough of the question to show it again later
//
// Lessons are identified by course slug + lesson slug (decisions.md D15, D16).
// v1 keyed them by course folder + lesson title; those stats were not migrated,
// and the v1 key is deleted on load.
//
// Every change re-reads storage first, so two open tabs can't overwrite each
// other. If storage is blocked (private mode) the stats live in memory for the
// page's lifetime.
(function (root) {
    'use strict';

    var KEY = 'quiz.stats.v2';
    var OLD_KEYS = ['quiz.stats.v1'];
    var MAX_QUESTIONS = 500;   // oldest un-flagged entries are dropped past this

    // Same format as CourseStore::SLUG on the server.
    function isSlug(value) {
        return typeof value === 'string' && value.length <= 80 && /^[a-z0-9]+(?:-[a-z0-9]+)*$/.test(value);
    }

    function create(getStorage) {
        var memory = null;

        try {
            var initial = getStorage();
            OLD_KEYS.forEach(function (key) {
                if (initial && initial.getItem(key) !== null) { initial.removeItem(key); }
            });
        } catch (e) { /* storage blocked: nothing to clean up */ }

        function empty() {
            return { quizzes: 0, answered: 0, correct: 0, lessons: {}, questions: {} };
        }

        function num(value) {
            return typeof value === 'number' && isFinite(value) && value >= 0 ? Math.floor(value) : 0;
        }

        // Accept whatever is stored, keep only well-formed parts.
        function normalize(raw) {
            var data = empty();
            if (!raw || typeof raw !== 'object') { return data; }
            data.quizzes = num(raw.quizzes);
            data.answered = num(raw.answered);
            data.correct = Math.min(num(raw.correct), data.answered);

            var lessons = raw.lessons && typeof raw.lessons === 'object' ? raw.lessons : {};
            Object.keys(lessons).forEach(function (key) {
                var l = lessons[key] || {};
                var answered = num(l.answered);
                data.lessons[key] = { quizzes: num(l.quizzes), answered: answered, correct: Math.min(num(l.correct), answered) };
            });

            var questions = raw.questions && typeof raw.questions === 'object' ? raw.questions : {};
            Object.keys(questions).forEach(function (id) {
                var q = questions[id];
                if (!q || typeof q.questionText !== 'string' || !Array.isArray(q.options)) { return; }
                if (!isSlug(q.course) || !isSlug(q.lesson)) { return; }   // they become a link in the review list
                data.questions[id] = {
                    id: id,
                    course: q.course,
                    lesson: q.lesson,
                    title: String(q.title || ''),
                    section: String(q.section || ''),
                    questionText: q.questionText,
                    options: q.options.map(function (o) { return { id: o.id, optionText: String(o.optionText) }; }),
                    correct_answer: q.correct_answer,
                    answerExplanationText: String(q.answerExplanationText || ''),
                    rating: q.rating === 'up' || q.rating === 'down' ? q.rating : null,
                    flagged: q.flagged === true,
                    result: q.result === 'correct' || q.result === 'incorrect' ? q.result : null,
                    at: num(q.at)
                };
            });
            return data;
        }

        function load() {
            var raw = null;
            try {
                var s = getStorage();
                raw = s ? s.getItem(KEY) : null;
            } catch (e) {
                return memory || (memory = empty());
            }
            if (raw === null) { return memory || empty(); }
            try { return normalize(JSON.parse(raw)); } catch (e) { return empty(); }
        }

        function save(data) {
            try {
                getStorage().setItem(KEY, JSON.stringify(data));
                memory = null;
            } catch (e) {
                memory = data;   // blocked or full: keep it for this page view
            }
        }

        function prune(data) {
            var ids = Object.keys(data.questions);
            if (ids.length <= MAX_QUESTIONS) { return; }
            ids.filter(function (id) { return !data.questions[id].flagged; })
                .sort(function (a, b) { return data.questions[a].at - data.questions[b].at; })
                .slice(0, ids.length - MAX_QUESTIONS)
                .forEach(function (id) { delete data.questions[id]; });
        }

        function update(fn) {
            var data = load();
            fn(data);
            prune(data);
            save(data);
            return data;
        }

        function lessonKey(course, lesson) {
            return course + '/' + lesson;
        }

        // cyrb53: small, well-spread string hash. Ids only need to be stable, not secret.
        function questionId(course, lesson, text) {
            var str = course + '\n' + lesson + '\n' + text;
            var h1 = 0xdeadbeef, h2 = 0x41c6ce57;
            for (var i = 0; i < str.length; i++) {
                var ch = str.charCodeAt(i);
                h1 = Math.imul(h1 ^ ch, 2654435761);
                h2 = Math.imul(h2 ^ ch, 1597334677);
            }
            h1 = Math.imul(h1 ^ (h1 >>> 16), 2246822507) ^ Math.imul(h2 ^ (h2 >>> 13), 3266489909);
            h2 = Math.imul(h2 ^ (h2 >>> 16), 2246822507) ^ Math.imul(h1 ^ (h1 >>> 13), 3266489909);
            return (4294967296 * (2097151 & h2) + (h1 >>> 0)).toString(36);
        }

        // Find or create the entry for a question snapshot:
        // {course, lesson, title, section, questionText, options, correct_answer, answerExplanationText, result}
        // course and lesson are slugs; title and section are display text.
        function entryFor(data, snap) {
            var id = questionId(snap.course, snap.lesson, snap.questionText);
            var q = data.questions[id];
            if (!q) {
                q = data.questions[id] = {
                    id: id,
                    course: snap.course,
                    lesson: snap.lesson,
                    title: snap.title || '',
                    section: snap.section || '',
                    questionText: snap.questionText,
                    options: snap.options.map(function (o) { return { id: o.id, optionText: String(o.optionText) }; }),
                    correct_answer: snap.correct_answer,
                    answerExplanationText: snap.answerExplanationText || '',
                    rating: null,
                    flagged: false,
                    result: null,
                    at: Date.now()
                };
            }
            if (snap.result === 'correct' || snap.result === 'incorrect') { q.result = snap.result; }
            return q;
        }

        // Rated or flagged questions are kept; anything else is dropped.
        function tidy(data, q) {
            if (!q.flagged && q.rating === null) { delete data.questions[q.id]; }
        }

        return {
            KEY: KEY,
            isSlug: isSlug,
            questionId: questionId,

            /** Count one submitted answer. `newQuiz` is true for the first answer of a lesson visit. */
            recordAnswer: function (a) {
                update(function (data) {
                    var lesson = data.lessons[lessonKey(a.course, a.lesson)] ||
                        (data.lessons[lessonKey(a.course, a.lesson)] = { quizzes: 0, answered: 0, correct: 0 });
                    data.answered++;
                    lesson.answered++;
                    if (a.correct) { data.correct++; lesson.correct++; }
                    if (a.newQuiz) { data.quizzes++; lesson.quizzes++; }
                    var q = a.questionId && data.questions[a.questionId];
                    if (q) { q.result = a.correct ? 'correct' : 'incorrect'; }
                });
            },

            /** 'up', 'down' or null (clears the rating). */
            setRating: function (snap, rating) {
                update(function (data) {
                    var q = entryFor(data, snap);
                    q.rating = rating === 'up' || rating === 'down' ? rating : null;
                    tidy(data, q);
                });
            },

            setFlag: function (snap, flagged) {
                update(function (data) {
                    var q = entryFor(data, snap);
                    q.flagged = flagged === true;
                    if (q.flagged) { q.at = Date.now(); }
                    tidy(data, q);
                });
            },

            /** Clear the flag by id (used by the review list). */
            unflag: function (id) {
                update(function (data) {
                    var q = data.questions[id];
                    if (!q) { return; }
                    q.flagged = false;
                    tidy(data, q);
                });
            },

            getQuestion: function (course, lesson, text) {
                return load().questions[questionId(course, lesson, text)] || null;
            },

            summary: function () {
                var data = load();
                var up = 0, down = 0, flagged = 0;
                Object.keys(data.questions).forEach(function (id) {
                    var q = data.questions[id];
                    if (q.rating === 'up') { up++; }
                    if (q.rating === 'down') { down++; }
                    if (q.flagged) { flagged++; }
                });
                return {
                    quizzes: data.quizzes,
                    answered: data.answered,
                    correct: data.correct,
                    percent: data.answered ? Math.round(100 * data.correct / data.answered) : null,
                    up: up, down: down, flagged: flagged
                };
            },

            lessonSummary: function (course, lesson) {
                var l = load().lessons[lessonKey(course, lesson)] || { quizzes: 0, answered: 0, correct: 0 };
                return {
                    quizzes: l.quizzes,
                    answered: l.answered,
                    correct: l.correct,
                    percent: l.answered ? Math.round(100 * l.correct / l.answered) : null
                };
            },

            /** Flagged questions, most recently flagged first. */
            flagged: function () {
                var data = load();
                return Object.keys(data.questions)
                    .map(function (id) { return data.questions[id]; })
                    .filter(function (q) { return q.flagged; })
                    .sort(function (a, b) { return b.at - a.at; });
            },

            reset: function () {
                save(empty());
                memory = null;
            }
        };
    }

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = create;   // for the Node tests: create(() => fakeStorage)
    } else {
        root.quizStats = create(function () { return root.localStorage; });
    }
})(typeof window !== 'undefined' ? window : globalThis);
