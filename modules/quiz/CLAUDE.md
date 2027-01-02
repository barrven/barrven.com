# quiz module (Infini Quiz)

Generates multiple-choice questions from course lessons using an
LLM API (OpenAI or Anthropic). Courses live in SQLite, loaded from seed files. Ported from the quiz feature of
`barrven/venabar.com-MVC`. Listed on `/projects`; not in the nav. The site-wide rules in the root `CLAUDE.md` apply
(strict types, `e()`, CSP, CSRF, `HttpException`). See `README.md`, and `docs/`
for the spec, plan and decisions.

## Layout

- `module.php`: routes `GET /quiz`, `GET`/`POST /quiz/new` (make a course), `GET`/`POST /quiz/edit/{course}` (edit
  your own course, D22), `GET /quiz/{course}`,
  `POST /quiz/{course}/visibility` and `.../delete` (owner only), `GET /quiz/{course}/{lesson}`,
  `GET /quiz/{course}/{lesson}/study` (read the lesson, D28),
  `POST /quiz/{course}/{lesson}/question`, `POST /quiz/{course}/{lesson}/rating` (slugs,
  `CourseStore::SLUG`), `POST .../flag`, and under `.../questions/{id}/`: `POST compare`, `GET`/`POST comments`,
  `POST comments/{id}/delete` (D27). Fixed routes come before the slug routes.
- `Controller.php`: thin; renders views, returns the generator's JSON, and passes checked
  thumbs up/down to `Modules\Analytics\Store::recordRating()` (D19).
- `CourseStore.php`: the only class that reads courses (`courses`, `sections`, `lessons`
  tables, `migrations/002_courses.sql`). Looks lessons up by slug. Takes the viewer's
  account id: a course comes back only if it is public or the viewer owns it, else null.
  `listed()` is the public list: built-in courses, then users' public ones (D23); search is
  every word in the title or description, bound as LIKE parameters with wildcards escaped.
- `CourseImport.php`: validates a seed file and upserts it by slug (sections and lessons
  replaced in one transaction; an unchanged file writes nothing). `bin/import-course.php`
  is its CLI. `create()` stores a signed-in user's course (private or public), picks the
  first free slug and enforces `CourseStore::MAX_OWNED` in one transaction. `update()` replaces an
  owned course's title, description and lessons (D22): the slug, owner, visibility and status stay, and a
  lesson with an unchanged title keeps its slug.
- `CourseBuilder.php`: pasted text to a seed-format course, by `#` / `##` headings (D21). No model.
  `toText()` is its inverse, used to fill the edit form.
- `CourseFile.php`: the text of a file attached on the new/edit form instead of pasting (D25): .md, .markdown or
  .txt, at most `MAX_BYTES`, sniffed as text (no NUL bytes, finfo `text/*`), decoded to UTF-8 (BOMs, UTF-16,
  Windows-1252). Never stored; the text then goes through `CourseBuilder` like pasted text.
- `CoursePrompt.php`: the copyable "have an AI write it" prompt on `/quiz/new` (`data/coursePrompt.md`, D24); the
  page's `course-prompt.js` fills in the title and description. Nothing is sent to a model.
- Generating a course (D29): `DraftController.php` (`/quiz/generate...`, its own routes and pages `views/generate.php`, `views/draft.php`),
  `CourseDrafts.php` (drafts, the per-draft lock and the daily limits; every read is scoped to the account), `CourseWriter.php` (builds the
  prompts from `data/outlinePrompt.txt` and `lessonPrompt.txt`, checks and cleans what comes back), `public/assets/quiz/generate.js`.
- `LessonText.php`: a lesson's Markdown as HTML for `views/study.php` (D28). Show lesson text only through it, and only
  when the lesson's `readable` is true.
- Bookmarks and notes (D31): `StudyController.php` (`/quiz/saved`, `POST .../bookmark`, `POST .../note`), `StudyStore.php` (`lesson_bookmarks`,
  `lesson_notes`, always scoped to the account; erased by `deleteFor()`), `LessonText::withNotes()` (the note boxes under the headings),
  `views/saved.php`, `public/assets/quiz/notes.js`.
- `LinkChecker.php`: whether a source the model named has a real page (D31). The only code that fetches an address we don't choose: keep its
  public-address, pinning and redirect checks.
- Pictures in lessons (D30): `ImageController.php` (`/quiz/edit/{course}/images...` for the owner, `GET /quiz/{course}/images/{id}` for readers),
  `CourseImages.php` (`lesson_images`, `migrations/006_lesson_images.sql`, files in `storage/uploads/quiz`, always re-encoded by GD via `Core\Image`),
  `public/assets/quiz/lesson-images.js` (the edit page's Pictures box). The text holds only `![description](image/<id>)`. Delete courses only
  through `CourseStore`, which removes the files too.
- Automatic pictures (D32): `PictureController.php` (`/quiz/edit/{course}/pictures`, one lesson per request), `PictureFinder.php` (model picks the
  spots and searches, then the files; tags go in the text), `Commons.php` (the only code that talks to Wikimedia; checks licences, retries "too
  busy"), `PictureJobs.php` (plans kept between tries, lessons done, turned-down files, daily limits; `migrations/008_auto_pictures.sql`),
  `views/pictures.php`, `public/assets/quiz/pictures.js`, `data/picture*Prompt.txt` and `*Schema.json`.
- `RateLimiter.php`: per-visitor hourly and global daily caps on live calls (SQLite,
  `migrations/001_rate_limit.sql`). `ClientIp.php`: the visitor's IP, Cloudflare-aware.
- `QuizGenerator.php`: builds the prompt from a `CourseStore::lesson()` record, calls the
  model (or the canned response when `QUIZ_MODE=test`), validates the reply, shuffles its options (D26).
- `History.php`: the questions already asked, per lesson, in the session
  (`$_SESSION['quiz_history']`, keyed `<course>/<lesson>`), capped. The controller reads
  it before a call and adds the returned question after.
- `QuestionStore.php`: the question bank (D27, `migrations/003_questions.sql`): every served question with its options,
  answer and explanation, ratings and flags (`question_votes`), comments, and the graph of similar questions
  (`question_links`, kind `same` or `related`; `group()` follows `same` links). Rows go with their course
  (foreign keys). The admin reads it at `/admin/questions` (`Modules\Admin\QuestionsController`).
- `Similarity.php`: word-only comparison, run when a question is saved. `QuestionLinker.php`: has the quiz's model
  compare a saved question's meaning with the 12 most alike in its course (`data/relatePrompt.txt`,
  `relateSchema.json`); its verdicts replace the word-only links.
- `Served.php`: the saved-question ids this session was given, and the random session value votes are stored under.
- `Llm/`: provider layer. `Client.php` (abstract: HTTP + the `generateJson()`
  contract), `OpenAi.php`, `Anthropic.php`, `Factory.php` (picks one from
  `QUIZ_MODEL_PROVIDER`).
- `views/index.php` ("Your courses", then the public list with a `?q=` search form; `search.js` filters live), `views/course.php` (this course's stats and review list,
  then sections and lessons, server-rendered; the accordion is `<details>`, no JS),
  `views/lesson.php` (quiz).
- `data/`: `seed/<slug>.json` built-in courses (format in `docs/decisions.md` D14),
  `quizPrompt.txt`, `responseSchema.json`, `exampleRes.json`.
- `bin/import-course.php`, `tests/run.php`, `docs/`.
- Assets: `public/assets/quiz/`: `quiz.css`, `quiz.js` (lesson page), `course-prompt.js` (new course page), `stats.js`
  (localStorage stats, no DOM), `progress.js` (lessons marked as read, `quiz.read.v1`), `stats-panel.js` (course page stats and review list, for
  that course only).

## Config (`.env`, git-ignored)

- `QUIZ_MODEL_PROVIDER`: `openai` (default) or `anthropic`.
- `QUIZ_MODEL`: model id for that provider. Empty uses the provider's default
  (`gpt-4o-mini` / `claude-haiku-5-5`).
- `QUIZ_API_KEY`: key for that provider. Required for real questions.
- `QUIZ_LIMIT_PER_HOUR` (per visitor, default 30) and `QUIZ_LIMIT_PER_DAY` (everyone,
  default 300): rate limits on live calls. `0` = off.
- Course writing (D29), all optional: `QUIZ_COURSE_PROVIDER`, `QUIZ_COURSE_API_KEY`, `QUIZ_COURSE_MODEL` (default: the quiz's provider and
  key, `claude-sonnet-5-6` on Anthropic); `QUIZ_COURSE_LESSONS_PER_ACCOUNT` (40) / `_PER_DAY` (200) and `QUIZ_COURSE_OUTLINES_PER_ACCOUNT` (10) /
  `_PER_DAY` (50) per day, `0` = off.
- Automatic pictures (D32), all optional: `QUIZ_PICTURE_LESSONS_PER_ACCOUNT` (100) / `_PER_DAY` (300) lessons looked at a day, `0` = off;
  `QUIZ_COMMONS_CONTACT`, an address or URL sent to Wikimedia in the User-Agent, which its policy asks for (nothing is sent when unset). The model
  and key are course writing's.
- `QUIZ_MODE=test`: serve `data/exampleRes.json` instead of calling a provider.

## Commands

- Load courses: `php modules/quiz/bin/import-course.php modules/quiz/data/seed/*.json`.
  Safe to re-run; run it after every deploy (on the server as `sudo -u www-data`, so a new
  `quiz.sqlite` belongs to the web user). Until it runs, `/quiz` lists no courses.
- Tests: `php modules/quiz/tests/run.php` (never calls a provider; HTTP is faked; courses
  go into in-memory databases) and `node modules/quiz/tests/stats.test.js` (the stats
  storage logic).
- Run: `QUIZ_MODE=test ./serve.sh`, then open `/quiz`.

## Rules specific to this module

- Who is signed in comes from `Modules\Account\Auth::user()` (the site accounts shared
  with the tier list, `docs/decisions.md` D20). Never read the session key or
  `account.sqlite` directly, and don't add quiz-only accounts.
- Courses are read only through `CourseStore`, by slug. No request value goes near the
  filesystem. A draft course, or a private one seen by anyone but its owner, answers 404,
  the same as one that doesn't exist. Pass the viewer (`Auth::user()['id']`) to every
  `CourseStore` read that serves a page or a question; owner actions check `owner_id` in SQL.
- User-made course text is as untrusted as model output: escape it, and it only ever reaches the
  model inside the lesson boundary (D18). The model writes lesson text only through `CourseWriter` (D29).
- Core 1 is quiz-only: never show its lesson text or set `"readable": true` in its seed file unless the owner confirms
  the right to publish it (D28).
- A slug never changes once published (D15): links and visitors' stats depend on it.
  Edit titles freely; don't rename slugs in a seed file.
- Visitors see provider errors only as `The <provider> API request failed with status N.`
  The provider's `error.message` (key redacted) goes to `storage/logs/quiz.log`, and
  into the response only under `APP_DEBUG`. Never show or log the key or the full
  response body. First place to look when the quiz errors: `storage/logs/quiz.log`.
- Only live provider calls are rate limited, and the check happens in the controller
  before the call. Never read `HTTP_CF_CONNECTING_IP` directly; go through
  `ClientIp::resolve()`, which ignores it unless the connection is from Cloudflare.
- Stats are browser-only (`localStorage` key `quiz.stats.v2`, keyed by course and lesson
  slugs), except thumbs and review flags, which `quiz.js` also posts to `.../rating` and `.../flag`. The question bank
  (D27) keeps both; the visitor stats keep thumbs (D19). Those endpoints record only questions this session was served
  (`Served`, `History`), and always answer 204. Go through `window.quizStats`; don't read or write the key from the pages. A change
  to the stored shape needs a new key version and a migration in `stats.js` (v1 to v2 was a
  one-time exception with no migration, D16). Build review/stats DOM with `textContent`.
- Model output is untrusted. It goes through `QuizGenerator::isValidQuestion()` (fields,
  length caps, unique option ids) before reaching the client.
- Lesson text and titles go in the user message inside a random `<lesson-xxxxxx>` boundary,
  never in the system prompt (D18). The system prompt is only `quizPrompt.txt` plus the
  boundary note.
- Anything that takes a saved question's id must go through `Controller::servedQuestion()`: ids are guessable, and a
  question may come from a private course. Saving or comparing a question must never cost the visitor their question.
- A comment is shown on every rewording of its question, never across courses. Erase an account's comments in
  `QuestionStore::deleteCommentsBy()` (called by `Modules\Account\AccountDeleter`).
- Nothing from the request goes into the question prompt (course writing takes the topic and outline, inside the boundary, D29); the route's slugs only select a lesson. The
  do-not-repeat history comes from `History` (the session), never from the browser.
- Build DOM in JS with `textContent`, never `innerHTML` with model or course text.
- The API call goes through `site.postJson()` so it carries the CSRF token.
- New behaviour gets a check in `tests/run.php`.

## Adding a provider

1. Add `Llm/<Name>.php` extending `Client`: implement `name()` and `generateJson()`,
   build the request, call `$this->post()`, return `['data' => array]` or
   `['error' => string]`. Set `DEFAULT_MODEL`.
2. Register it in `Llm/Factory.php` `PROVIDERS`.
3. Add request/response checks to `tests/run.php` using the fake transport.

## Adding a course (as a user)

A signed-in user pastes text at `/quiz/new`; `CourseBuilder` splits it by headings and
`CourseImport::create()` stores it as theirs. Limits: `CourseBuilder::MAX_*` (lesson, total,
lessons) and `CourseStore::MAX_OWNED` courses per account. With no text yet, the form's "Have an AI write it" box
gives a prompt to paste into any AI chat (D24); its reply is pasted back as the text. Public means anyone can open it, and
it is on the public list (D23). Instead of pasting, the text can come from an attached .md or .txt file (`CourseFile`, D25). PDF/DOCX upload and model-proposed structure (D17) are not built.

## Editing a course (as a user)

The owner of a user-made course opens `/quiz/edit/{course}` (linked from the course page and "Your courses"),
changes the title, description or text, and saves. Built-in courses are edited in their seed file, not here
(an import would overwrite a database edit). Lessons are matched by title, so renaming a lesson changes its
link (D22); the course's own slug never changes. `edit` is a reserved course slug.

## Adding a course (built-in)

1. Write `data/seed/<slug>.json` (format 1, D14): `format`, `slug`, `title`,
   `description`, `sections[{title, description, lessons[{slug, title, content}]}]`.
   Optional `"readable": true` lets visitors read the lessons (D28); without it the course is quiz-only.
   UTF-8 only; convert Windows-1252 text before it goes in. Titles without numbers
   (positions number them); slugs `[a-z0-9]+(-[a-z0-9]+)*`, at most 80 characters, lesson
   slugs unique within the course, course slug not in `CourseImport::RESERVED`.
2. Run the import; it lists every problem in the file if it rejects it.
3. Run the tests, then check the course at `/quiz/<slug>`. A course with no lessons is not
   listed.
