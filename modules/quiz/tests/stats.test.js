// Tests for public/assets/quiz/stats.js:  node modules/quiz/tests/stats.test.js
// No dependencies. Exits non-zero if any check fails.
'use strict';

const path = require('path');
const create = require(path.join(__dirname, '../../../public/assets/quiz/stats.js'));

let passed = 0;
let failed = 0;
function check(name, ok) {
    if (ok) { passed++; console.log('  ok   ' + name); } else { failed++; console.log('  FAIL ' + name); }
}

function fakeStorage(initial) {
    const map = new Map(Object.entries(initial || {}));
    return {
        getItem: (k) => (map.has(k) ? map.get(k) : null),
        setItem: (k, v) => { map.set(k, String(v)); },
        removeItem: (k) => { map.delete(k); },
        map,
    };
}

const C = 'comptia-a-plus-core1';
const D = 'what-is-a-cpu';
const snap = (text, extra) => Object.assign({
    course: C, lesson: D, title: 'What Is a CPU', section: 'Section 4: CPUs', questionText: text,
    options: [{ id: 1, optionText: 'a' }, { id: 2, optionText: 'b' }],
    correct_answer: 2, answerExplanationText: 'because',
}, extra || {});

console.log('Counting');
let store = fakeStorage();
let stats = create(() => store);
check('starts empty with a null percent', JSON.stringify(stats.summary()) ===
    JSON.stringify({ quizzes: 0, answered: 0, correct: 0, percent: null, up: 0, down: 0, flagged: 0 }));
stats.recordAnswer({ course: C, lesson: D, correct: true, newQuiz: true });
stats.recordAnswer({ course: C, lesson: D, correct: false, newQuiz: false });
stats.recordAnswer({ course: C, lesson: D, correct: true, newQuiz: false });
let s = stats.summary();
check('counts answered and correct', s.answered === 3 && s.correct === 2);
check('percent is rounded', s.percent === 67);
check('a quiz is counted once per visit (newQuiz)', s.quizzes === 1);
stats.recordAnswer({ course: C, lesson: D, correct: true, newQuiz: true });
check('a second visit is a second quiz', stats.summary().quizzes === 2);
stats.recordAnswer({ course: C, lesson: 'modern-cpus', correct: false, newQuiz: true });
let l = stats.lessonSummary(C, D);
check('lesson stats are separate from other lessons', l.answered === 4 && l.correct === 3 && l.quizzes === 2 && l.percent === 75);
check('overall stats add up across lessons', stats.summary().answered === 5);
check('unknown lesson is all zeros', JSON.stringify(stats.lessonSummary(C, 'nope')) ===
    JSON.stringify({ quizzes: 0, answered: 0, correct: 0, percent: null }));

console.log('Persistence');
const again = create(() => store);
check('a fresh instance reads what was saved', again.summary().answered === 5);
check('stored under one versioned key', [...store.map.keys()].join() === 'quiz.stats.v2');
store.map.set('quiz.stats.v2', 'not json{{');
check('corrupt storage falls back to empty', create(() => store).summary().answered === 0);
store.map.set('quiz.stats.v2', JSON.stringify({ answered: 2, correct: 99, lessons: 'x', questions: { a: { nope: 1 } } }));
s = create(() => store).summary();
check('malformed fields are repaired (correct cannot exceed answered; junk questions dropped)',
    s.answered === 2 && s.correct === 2 && s.flagged === 0);

console.log('v1 stats (decisions.md D16)');
const v1 = JSON.stringify({ quizzes: 3, answered: 9, correct: 4, lessons: {}, questions: {} });
store = fakeStorage({ 'quiz.stats.v1': v1 });
s = create(() => store).summary();
check('v1 stats are not carried over', s.answered === 0 && s.quizzes === 0);
check('the v1 key is deleted on load', !store.map.has('quiz.stats.v1'));
store = fakeStorage({ 'quiz.stats.v1': v1, 'quiz.stats.v2': JSON.stringify({ answered: 1, correct: 1 }) });
check('v2 data is kept when v1 is deleted', create(() => store).summary().answered === 1 && !store.map.has('quiz.stats.v1'));
store = fakeStorage();
stats = create(() => store);
const goodQ = { questionText: 'ok', options: [], course: C, lesson: D, rating: 'up' };
store.map.set('quiz.stats.v2', JSON.stringify({ questions: {
    a: goodQ,
    b: Object.assign({}, goodQ, { questionText: 'path', course: '../admin' }),
    c: Object.assign({}, goodQ, { questionText: 'title', lesson: '12. What Is a CPU' }),
    d: Object.assign({}, goodQ, { questionText: 'v1 shape', course: undefined, detail: D }),
} }));
check('stored questions without valid course and lesson slugs are dropped', stats.summary().up === 1);
check('isSlug matches the server format',
    stats.isSlug('what-is-a-cpu') && stats.isSlug('32-bit') && !stats.isSlug('A-b') && !stats.isSlug('a--b')
    && !stats.isSlug('-a') && !stats.isSlug('a/b') && !stats.isSlug('x'.repeat(81)) && !stats.isSlug(5));

console.log('Two tabs');
store = fakeStorage();
const tabA = create(() => store);
const tabB = create(() => store);
tabA.recordAnswer({ course: C, lesson: D, correct: true, newQuiz: true });
tabB.recordAnswer({ course: C, lesson: D, correct: true, newQuiz: true });
tabA.recordAnswer({ course: C, lesson: D, correct: false, newQuiz: false });
check('changes from two instances are merged, not overwritten', tabA.summary().answered === 3 && tabB.summary().quizzes === 2);

console.log('Ratings and flags');
store = fakeStorage();
stats = create(() => store);
const q1 = snap('What is a CPU?');
stats.setRating(q1, 'up');
check('thumbs up is counted', stats.summary().up === 1 && stats.summary().down === 0);
stats.setRating(q1, 'down');
check('changing the rating moves the count', stats.summary().up === 0 && stats.summary().down === 1);
check('getQuestion returns the saved entry', stats.getQuestion(C, D, 'What is a CPU?').rating === 'down');
stats.setRating(q1, null);
check('clearing the rating of an un-flagged question removes the entry',
    stats.getQuestion(C, D, 'What is a CPU?') === null && stats.summary().down === 0);

stats.setFlag(q1, true);
check('flagging keeps the whole question for later', (() => {
    const f = stats.flagged();
    return f.length === 1 && f[0].questionText === 'What is a CPU?' && f[0].options.length === 2
        && f[0].correct_answer === 2 && f[0].answerExplanationText === 'because' && f[0].lesson === D
        && f[0].title === 'What Is a CPU' && f[0].section === 'Section 4: CPUs';
})());
stats.setRating(q1, 'up');
stats.setRating(q1, null);
check('clearing a rating keeps a flagged question', stats.flagged().length === 1);
const id = stats.flagged()[0].id;
stats.unflag(id);
check('unflag removes a question that has no rating', stats.flagged().length === 0 && stats.summary().flagged === 0);
stats.setRating(q1, 'up');
stats.setFlag(q1, true);
stats.unflag(id);
check('unflag keeps a rated question', stats.getQuestion(C, D, 'What is a CPU?').rating === 'up' && stats.summary().flagged === 0);
stats.setFlag(q1, false);
stats.setRating(q1, null);

check('the same text in another lesson is a different question',
    stats.questionId(C, D, 'x') !== stats.questionId(C, 'modern-cpus', 'x'));
check('question ids are stable', stats.questionId(C, D, 'x') === create(() => store).questionId(C, D, 'x'));

console.log('Review list');
store = fakeStorage();
stats = create(() => store);
const realNow = Date.now;
let clock = 1000;
Date.now = () => clock;
stats.setFlag(snap('first'), true);
clock = 2000;
stats.setFlag(snap('second'), true);
clock = 3000;
stats.setFlag(snap('third'), true);
Date.now = realNow;
check('flagged questions are newest first', stats.flagged().map((q) => q.questionText).join() === 'third,second,first');
stats.recordAnswer({ course: C, lesson: D, correct: false, newQuiz: true, questionId: stats.questionId(C, D, 'second') });
check('an answer updates the stored result of a flagged question',
    stats.flagged().find((q) => q.questionText === 'second').result === 'incorrect');
stats.setFlag(snap('first', { result: 'correct' }), true);
check('flagging with a known result stores it', stats.flagged().find((q) => q.questionText === 'first').result === 'correct');

console.log('Limits');
store = fakeStorage();
stats = create(() => store);
clock = 0;
Date.now = () => clock;
stats.setFlag(snap('keep-me'), true);
for (let i = 1; i <= 520; i++) { clock = i; stats.setRating(snap('rated ' + i), 'up'); }
Date.now = realNow;
const total = Object.keys(JSON.parse(store.map.get('quiz.stats.v2')).questions).length;
check('entries are capped at 500', total === 500);
check('a flagged question is never dropped by the cap', stats.getQuestion(C, D, 'keep-me') !== null);
check('the oldest rated entries are dropped first',
    stats.getQuestion(C, D, 'rated 1') === null && stats.getQuestion(C, D, 'rated 520') !== null);

console.log('Reset');
stats.recordAnswer({ course: C, lesson: D, correct: true, newQuiz: true });
stats.reset();
check('reset clears everything', JSON.stringify(stats.summary()) ===
    JSON.stringify({ quizzes: 0, answered: 0, correct: 0, percent: null, up: 0, down: 0, flagged: 0 }) && stats.flagged().length === 0);

console.log('Per course');
store = fakeStorage();
stats = create(() => store);
const C2 = 'comptia-a-plus-core2';
stats.recordAnswer({ course: C, lesson: D, correct: true, newQuiz: true });
stats.recordAnswer({ course: C, lesson: 'modern-cpus', correct: false, newQuiz: true });
stats.recordAnswer({ course: C2, lesson: 'malware', correct: true, newQuiz: true });
stats.setRating(snap('c1 good'), 'up');
stats.setFlag(snap('c1 flagged'), true);
stats.setRating(snap('c2 bad', { course: C2, lesson: 'malware' }), 'down');
stats.setFlag(snap('c2 flagged', { course: C2, lesson: 'malware' }), true);
check('courseSummary adds up only that course\'s lessons, ratings and flags',
    JSON.stringify(stats.courseSummary(C)) === JSON.stringify({ quizzes: 2, answered: 2, correct: 1, percent: 50, up: 1, down: 0, flagged: 1 })
    && JSON.stringify(stats.courseSummary(C2)) === JSON.stringify({ quizzes: 1, answered: 1, correct: 1, percent: 100, up: 0, down: 1, flagged: 1 }));
check('a course with nothing saved is all zeros',
    JSON.stringify(stats.courseSummary('other')) === JSON.stringify({ quizzes: 0, answered: 0, correct: 0, percent: null, up: 0, down: 0, flagged: 0 }));
check('a course slug that is a prefix of another does not pick up its stats',
    stats.courseSummary('comptia-a-plus').answered === 0);
check('flagged(course) lists only that course; flagged() lists all',
    stats.flagged(C).map((q) => q.questionText).join() === 'c1 flagged'
    && stats.flagged(C2).map((q) => q.questionText).join() === 'c2 flagged' && stats.flagged().length === 2);
stats.resetCourse(C);
check('resetCourse erases that course\'s counts, ratings and flags',
    stats.courseSummary(C).answered === 0 && stats.courseSummary(C).up === 0 && stats.flagged(C).length === 0
    && stats.lessonSummary(C, D).answered === 0);
check('resetCourse leaves other courses alone',
    JSON.stringify(stats.courseSummary(C2)) === JSON.stringify({ quizzes: 1, answered: 1, correct: 1, percent: 100, up: 0, down: 1, flagged: 1 }));
check('resetCourse keeps the overall totals consistent', (() => {
    const all = stats.summary();
    return all.answered === 1 && all.correct === 1 && all.quizzes === 1 && all.down === 1 && all.flagged === 1;
})());

console.log('Storage blocked');
const blocked = create(() => { throw new Error('SecurityError'); });
blocked.recordAnswer({ course: C, lesson: D, correct: true, newQuiz: true });
blocked.setFlag(snap('mem'), true);
check('works in memory when storage is unavailable', blocked.summary().answered === 1 && blocked.flagged().length === 1);
const full = { getItem: () => null, setItem: () => { throw new Error('QuotaExceededError'); } };
const quota = create(() => full);
quota.recordAnswer({ course: C, lesson: D, correct: true, newQuiz: true });
check('a full or failing setItem does not throw and keeps the data in memory', quota.summary().answered === 1);

console.log(`\n${passed} passed, ${failed} failed`);
process.exit(failed === 0 ? 0 : 1);
