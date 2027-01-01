# Plan

## Done

- [x] Port the quiz feature out of `venabar.com-MVC` as a standalone app, later wired in as `modules/quiz`.
- [x] Copy the Core 1 transcripts, manifests, prompt, schema and canned response.
- [x] Fix the original's path traversal, `\<history>` typo, submit-with-no-selection
  crash and missing-`.env` exception.
- [x] Dependency-free test runner (`tests/run.php`) and a manual browser check of both pages.
- [x] Stats in localStorage: quizzes, answered, correct, thumbs up/down, flag for review.
- [x] Rate limit live calls: per visitor per hour, plus a global daily cap.
- [x] Wire into the site as `modules/quiz`: shared layout and tokens, CSRF-aware API
  call, card on `/projects`.
- [x] Do-not-repeat history kept in the session instead of sent by the browser
  (`decisions.md` D18a).
- [x] Sign-in with the site accounts shared with the tier list (`modules/account`,
  `decisions.md` D20). The course list tells signed-out visitors they can make their own
  quizzes once signed in, with log-in and sign-up links.
- [x] **Courses in SQLite, with a URL per course and lesson** (`decisions.md` D14–D16, D18).
  - [x] `migrations/002_courses.sql`: `courses`, `sections`, `lessons`.
  - [x] One-off conversion of the Core 1 manifest and transcripts into
    `data/seed/comptia-a-plus-core1.json`: UTF-8, clean section titles, lesson titles
    without numbers, slugs. `data/courses/` deleted (Core 2's empty manifest with it).
  - [x] `bin/import-course.php <file>...`, safe to re-run. Documented in the README; run it
    after each deploy.
  - [x] `CourseStore` replaces `Courses`; `QuizGenerator` takes a lesson record
    instead of a file path. `CourseImport` validates and writes.
  - [x] Routes and views: `/quiz`, `/quiz/{course}`, `/quiz/{course}/{lesson}`,
    `POST /quiz/{course}/{lesson}/question`. Old routes dropped. `picker.js` deleted: the
    course page is server-rendered and its accordion is `<details>`.
  - [x] Prompt layout (D18): lesson text in the user message inside a random boundary;
    length caps on question, option and explanation text.
  - [x] `stats.js` to `quiz.stats.v2` keyed by slugs, no migration; `quiz.stats.v1` deleted.
  - [x] Tests: slug lookup replaces the path-safety tests; import is idempotent and
    rejects a malformed seed file; routes resolve; draft and private courses 404.
  - [x] Updated `spec.md`, the module `CLAUDE.md` (layout, rules, "Adding a course")
    and `README.md`.

- [x] **Make a course by pasting text** (`decisions.md` D21): `/quiz/new`, headings split the
  text into sections and lessons, private or public-by-link, owner can switch and delete.
  `CourseBuilder`, `CourseImport::create()`, owner-aware `CourseStore`, tests, privacy policy.

- [x] **Read a course** (`decisions.md` D28): a study page per lesson, read marks, Core 1 kept quiz-only.

## Next

Roughly in priority order, carried over from the original `todo.md`. (Item 1, courses in
SQLite, is done; see above.)

2. **Better questions.** Use the course name and description in the prompt (the
   course data has them but they are mostly empty). Try less transcript and more
   variety. Consider a "quiz mode" that omits the transcript.
3. **Fill in Core 2.** As a seed file `data/seed/comptia-a-plus-core2.json` (D14).
4. **Server-side stats.** Local stats exist (localStorage). Moving them to SQLite would
   need an identity first, and would let stats follow you across devices.
5. **Use the accounts.** Owned courses exist (D21); stats across devices (4) still key on
   `Auth::user()['id']` and are not built.
6. **Create a course from uploaded documents** (D17). Pasted text exists (D21); this adds PDF
   and DOCX extraction, model-proposed structure, the review step, the ingest worker on cron and
   upload quotas. Reuse `CourseBuilder`'s cleaning and `CourseImport::create()`.
6a. **Edit a user's course** (rename, edit lesson text, add or remove lessons). Today a user
   deletes and re-pastes.
7. **Follow-up questions** about the current question (chat).
8. **Course generation** from a described goal. Can reuse the seed format and the
   review step from D17, but needs its own decision: here the model does write lesson
   text.

## Open questions

- Are 30/hour per visitor and 300/day overall the right limits? Check
  `storage/db/quiz.sqlite` after a while to see real usage.
- Which provider and model should be the default? Compare question quality and
  cost for `gpt-4o-mini` and `claude-haiku-5-5` on the same lessons.
- Add more providers (Gemini, or any OpenAI-compatible endpoint with a base URL)?
- Should the quiz link appear in the main nav, or stay under Projects only?
- Should the seed import run by hand after `git pull` (as now), or from `install.sh`?
- Should a fixed route under `/quiz` ever be added (`/quiz/new` for uploads), its word
  goes in `CourseImport::RESERVED`; `api` and `new` are reserved already. Any others?
- Upload limits: file size, extracted characters, files per user per day, and the
  maximum lesson length (every question re-sends the whole lesson).
- Should public courses ever be listed (with admin approval, D17), or stay link-only (D21)?
- Are the paste limits in D21 right (20,000 characters a lesson, 100 lessons, 10 courses)?
