# Decisions

Short records of choices that are not obvious from the code.

## D1. A barrven.com module

The quiz was first built as a standalone app, then wired into the site as
`modules/quiz`. It uses the site's router, layout, CSRF check and CSP, so the
API call goes through `site.postJson()` and the page shares the header and
styles. It is listed on `/projects` (`'project' => true`) and not in the nav
(`'nav' => null`), like the drone and randomizer modules. The standalone front
controller, layout, `.env` parser and theme code were deleted.

## D2. Kept the stack: plain PHP, no Composer

Matches the original and barrven.com. Config comes from the site's `.env`
(`QUIZ_MODEL_PROVIDER`, `QUIZ_MODEL`, `QUIZ_API_KEY`, `QUIZ_MODE`) via `getenv()`.

## D3. Dropped jQuery and the Font Awesome CDN

The original loaded both from CDNs for DOM building and two arrow icons. Vanilla
JS covers it and unicode arrows replace the icons. It matches barrven.com's "no
third-party script CDNs" rule and the `script-src 'self'` CSP.

## D4. Lessons are resolved through the manifests

*Superseded by D14: lessons are looked up by slug in SQLite and there are no lesson files.*

The original built a file path straight from `?course=` and `?detail=`, so
`course=../../..` could read arbitrary `.txt` files into the prompt.
`Courses::lesson()` now requires the course folder and the exact sub-section
title to exist in a manifest, and derives the section from the manifest. A client
can no longer choose a path or inject its own `<section>` text into the prompt.
Tests cover the traversal cases.

## D5. Routes under `/quiz`

*Superseded by D15: one URL per course and lesson.*

`GET /quiz` (picker), `GET /quiz/lesson` (the original's `quizDetail`),
`POST /quiz/api/question` (the original's `get-quiz`). The original's
`?page=...&mode=api` scheme is gone.

## D6. Model output is validated before it reaches the client

The schema asks for the right shape but doesn't promise `correct_answer` matches
an option. `isValidQuestion()` checks the fields and that match, and a bad
response becomes a 502 rather than a quiz that can't be answered.

## D7. CSRF now protects the API

The original endpoint had no protection against other sites triggering it. As a
module it inherits the site's CSRF and same-origin check on every POST. That is
not a rate limit; see `plan.md` item 1.

## D8. Left behind from the original

- `app/model/quizDetail.php`: entirely commented-out dead code.
- `courses/comptia a+ core1-original/`: an older copy of the transcripts the app
  doesn't read.
- `quizPrompt-v1.txt`, `quizPrompt-ex-25.txt`, `example chat history.txt`: prompt
  experiments. All stay in the `venabar.com-MVC` history.
- The light/dark toggle: the site is dark-only.
- Everything else in that repo (CV, projects page, examples).

## D9. Test mode returns one fixed question

Carried over: `QUIZ_MODE=test` always returns `exampleRes.json`. It is enough to
check the UI offline. It does not exercise the history logic, which the unit
tests cover instead. The key was `APP_MODE` in the original; it was renamed
because barrven.com already uses `APP_*` keys for other things.

## D10. Tests live in the module

The site has no test runner, so `modules/quiz/tests/run.php` is a plain PHP
script that boots the site's `bootstrap.php` and checks the module's classes and
its `module.php`. Run it with `php modules/quiz/tests/run.php`.

## D11. Provider layer instead of an OpenAI-only client

`Llm\Client` is the one contract: `generateJson(system, user, schema)` returns
the parsed object or a safe error. `OpenAi` uses `json_schema` structured output.
`Anthropic` offers a single tool whose input schema is the response schema and
reads the tool's input as the answer. `Factory`
maps `QUIZ_MODEL_PROVIDER` to a class. `QuizGenerator` and the controller know
nothing about request formats, and every provider's answer goes through the same
`isValidQuestion()` check.

- One key variable (`QUIZ_API_KEY`), not one per provider: the quiz uses a single
  provider at a time, and a switch is a three-line `.env` change.
- Visitors see only "the <provider> API request failed with status N". The
  provider's own `error.message` (key redacted, 300 characters) goes to
  `storage/logs/quiz.log` on every failure and is appended to the response only
  when `APP_DEBUG` is on. The full response body is never shown or logged.
- The response schema file stays in OpenAI's `{name, strict, schema}` format.
  `Anthropic` unwraps `schema`. A provider that needs a different dialect (Gemini
  rejects `additionalProperties`) should convert it in its own class.
- OpenAI calls now send `max_completion_tokens` instead of `max_tokens`. The
  newer name works for current models; the old one is rejected by the o-series.
- Tests fake the HTTP call, so request shape and response parsing are checked
  for both providers without keys or network.
- `tool_choice` is `auto`, not a forced tool. The first version forced it and
  `claude-sonnet-5-5` answered HTTP 400 "tool_choice: type tool and any are not
  supported for this model". With `auto`, a plain-text reply that contains the JSON
  object is accepted as a fallback. Checked live against `claude-sonnet-5-5`.
- OpenAI is covered by faked-HTTP tests only; it has not been called live.

## D12. Rate limit: per visitor per hour plus a global daily cap

A live question is a billed LLM call, and CSRF only stops other sites, not someone
clicking Next forever. `RateLimiter` allows `QUIZ_LIMIT_PER_HOUR` per visitor
(default 30) and `QUIZ_LIMIT_PER_DAY` overall (default 300). The per-visitor limit
stops one person using the budget, and the global cap bounds the worst case even if
someone rotates IPs. At 300 a day the worst case is 300 calls, whatever they cost.

- **Rolling windows in SQLite**, in the module's own database, so the limits hold
  across PHP processes and survive restarts. Check and insert run in one
  `BEGIN IMMEDIATE` transaction, so concurrent requests can't both slip under.
- **Fails closed.** If the database can't be reached the request errors and no LLM
  call is made, rather than running unlimited.
- **Visitor = IP, resolved for Cloudflare.** Behind Cloudflare `REMOTE_ADDR` is an
  edge address shared by everyone, so a naive limit would throttle all visitors as
  one. `CF-Connecting-IP` is trusted only when the connection comes from Cloudflare's
  published ranges (hardcoded in `ClientIp`); a spoofed header from anywhere else is
  ignored. If the list goes stale, a new Cloudflare address falls back to
  `REMOTE_ADDR`, which makes the limit stricter, never bypassable. Update from
  https://www.cloudflare.com/ips/ occasionally.
- **Stores a hash of the IP**, not the address.
- **A call counts once it is let through**, even if the provider fails, because the
  attempt is what costs. Blocked calls, unknown lessons and test mode don't count.
- **A visitor who keeps the page open still hits the limit**, because it counts API
  calls, not page loads. Shared networks (office, school) share one allowance.

## D13. Stats live in localStorage, not the server

Stats, thumbs and review flags are stored in the visitor's browser. There are no
accounts (the site has none for this module) and so nothing to attach server-side
stats to; localStorage needs no schema, no endpoint, no extra rate-limit surface, and
sends nothing about the visitor anywhere. The cost is that stats don't follow you
across browsers or devices and vanish if site data is cleared.

- **`stats.js` is separate from the pages** and exports a factory that takes a storage
  getter, so Node tests (`tests/stats.test.js`) run it against a fake storage with no
  browser. The pages call `window.quizStats`.
- **Every change reads storage first**, so lessons open in several tabs (the picker opens
  them in new tabs) don't overwrite each other's counts.
- **"Quiz" = a lesson visit with at least one answer.** The app has no fixed-length quiz,
  just an endless stream of questions per lesson, so a visit is the closest unit.
  "Answered" is the per-question count.
- **Only rated or flagged questions are stored**, with the full question, so the review
  list works without re-asking the model. Nothing else about questions is kept, which
  keeps the data small. Capped at 500 entries; flagged ones are never evicted.
- **Question identity is a hash of course + lesson + text**, so a repeated question
  shows its saved thumb and flag. A rephrased question counts as a different one.
- **Stored data is validated on read** (corrupt or hand-edited JSON falls back to
  defaults), and the pages build the DOM with `textContent`, so a tampered store can't
  inject markup.
- **Reset takes two clicks** rather than a browser `confirm()` dialog.
- Not covered by automated tests: the DOM wiring in `quiz.js` and `stats-panel.js`. It was
  checked by hand in a browser.
- Later changes: the panel moved to each course page and shows only that course (added up
  from its lessons, so the stored shape didn't change); and thumbs up/down are now also
  reported to the server (D19). Everything else is still browser-only.

## D14. Courses move to SQLite, seeded from one file per course

**Status: built.** As described below, plus these details settled while building it:

- **Lesson positions count across the whole course** (1..126 for Core 1), not per
  section, so the numbers in the UI match the original course. Section positions are
  1..n. Both are set by the import from the order in the file.
- **`CourseImport` writes, `CourseStore` reads.** The import validates the whole file
  first and reports every problem with its path (`sections[3].lessons[2].slug: ...`).
  It compares the file with `CourseStore::export()` and writes nothing when they match,
  so running it after every deploy leaves ids and `updated_at` alone. Unknown keys are
  ignored. Titles are one line, at most 200 characters; descriptions at most 2000.
- **A seed file never replaces a user's course.** If the slug belongs to a row with an
  `owner_id`, the import refuses. `owner_id` is otherwise unused until accounts exist.
- **Visible = published, public and at least one lesson.** The same rule decides the
  course list and the 404s, so a published course with no lessons isn't reachable either.
- The Core 1 conversion was a one-off script, not kept: titles cleaned, the 37
  Windows-1252 transcripts converted to UTF-8 (NFC, LF line endings), slugs from titles
  (`+` as `plus`, so `what-is-the-comptia-a-plus`). The description was added then.
  Core 2's empty manifest was dropped rather than converted.

Today a course is a manifest (`data/courses/<name>.json`) plus one `.txt` file per
lesson, and the file is found by parsing the number off the lesson title
(`"12. What Is a CPU"` is `12.txt`). Core 1 is 127 files. The title does three jobs:
display text, file pointer, and the identity used in URLs and in visitors' stats, so
renaming or reordering a lesson breaks all three. 37 of the 126 transcripts are
Windows-1252 and are converted on every read. Core 2 is an empty manifest that still
shows up in the picker.

- **Storage.** `courses`, `sections` and `lessons` tables in `storage/db/quiz.sqlite`
  (which already exists for the rate limiter), added by `migrations/002_courses.sql`.
  Lesson text lives in `lessons.content`, converted to UTF-8 once, on import.
- **Built-in courses are one JSON file each**, checked into git at
  `data/seed/<slug>.json` and loaded by `php modules/quiz/bin/import-course.php <file>`
  (like `admin/bin/create-admin.php`). The import is safe to run again: it upserts the
  course by slug and replaces its sections and lessons in one transaction. Slugs come
  from the file, so they survive a re-import.
- **One course format.** The seed file's shape is also the export/backup format and
  what the upload pipeline produces (D17), so there is one format to validate.
- **Why not files only:** user-made courses can't live in git (the server's checkout
  is the live site, and user content belongs in `storage/`), so a file-only design
  would end up with two storage backends. **Why not the database only:** the curated
  courses stay versioned in git and the database can be rebuilt from them.
- **`CourseStore` replaces `Courses`** and is the only class that reads courses, like
  `Blog\PostStore`. Lessons are looked up by slug, never by path, so request values
  can't reach the filesystem at all.
- Section titles are stored clean (`"CPUs"`, not `"Section 4: Book Chapter 3 - CPUs"`)
  and lesson titles without their number. Numbers shown in the UI come from `position`,
  so `Courses::sectionTitle()` goes away.
- Only published courses with at least one lesson are listed, so Core 2 stays out
  until it has content.

Seed file:

```json
{
  "format": 1,
  "slug": "comptia-a-plus-core1",
  "title": "CompTIA A+ Core 1",
  "description": "",
  "sections": [
    {
      "title": "CPUs",
      "description": "",
      "lessons": [
        { "slug": "what-is-a-cpu", "title": "What Is a CPU", "content": "A CPU, or Central Processing Unit, ..." }
      ]
    }
  ]
}
```

Tables (`002_courses.sql`; the upload tables in D17 come in a later migration):

```sql
CREATE TABLE courses (
    course_id   INTEGER PRIMARY KEY AUTOINCREMENT,
    slug        TEXT NOT NULL UNIQUE,
    title       TEXT NOT NULL,
    description TEXT NOT NULL DEFAULT '',
    owner_id    INTEGER,                        -- NULL = built-in course
    status      TEXT NOT NULL DEFAULT 'draft',   -- draft | processing | review | published | failed
    visibility  TEXT NOT NULL DEFAULT 'private', -- private | public
    created_at  INTEGER NOT NULL,
    updated_at  INTEGER NOT NULL
);

CREATE TABLE sections (
    section_id  INTEGER PRIMARY KEY AUTOINCREMENT,
    course_id   INTEGER NOT NULL REFERENCES courses(course_id) ON DELETE CASCADE,
    position    INTEGER NOT NULL,
    title       TEXT NOT NULL,
    description TEXT NOT NULL DEFAULT ''
);

CREATE TABLE lessons (
    lesson_id    INTEGER PRIMARY KEY AUTOINCREMENT,
    course_id    INTEGER NOT NULL REFERENCES courses(course_id) ON DELETE CASCADE,
    section_id   INTEGER NOT NULL REFERENCES sections(section_id) ON DELETE CASCADE,
    position     INTEGER NOT NULL,
    slug         TEXT NOT NULL,
    title        TEXT NOT NULL,
    content      TEXT NOT NULL,
    content_hash TEXT NOT NULL,
    UNIQUE (course_id, slug)
);
```

Built-in courses import as `status = 'published'`, `visibility = 'public'`.

## D15. Every course and lesson has its own URL, from a slug

**Status: built.** The question endpoint takes no body: the history stays in the session
(D18a, decided after this table was first written). The slug regex is in the routes, so a
malformed slug is a 404 at the router. "Draft and private courses answer 404 to everyone
but their owner": for now to everyone, since there are no owners until accounts exist.
`CourseImport::RESERVED` (`api`, `new`, and `edit` from D22) is the "refuses those words" list; it applies to
seed files today and to the slug generator when uploads come. The course page's accordion
is `<details>` rather than JS, so `picker.js` was deleted outright.

| Method | Path | Page |
|---|---|---|
| GET | `/quiz` | Course list (links) |
| GET | `/quiz/{course}` | One course: its sections and lessons |
| GET | `/quiz/{course}/{lesson}` | Quiz for one lesson |
| POST | `/quiz/{course}/{lesson}/question` | Next question (no body; history from the session) |

- **Slugs never change.** A slug is set once (for built-in courses, in the seed file;
  for uploaded courses, when the course is first published) and stays the same if the
  title is edited, so links survive edits. Format `[a-z0-9]+(-[a-z0-9]+)*`, at most 80
  characters. Course slugs are unique site-wide, lesson slugs within their course; a
  clash gets `-2`, `-3`, ...
- **Sections are not in the URL**, so moving a lesson to another section or
  reordering it doesn't change its link.
- **The question API sits under the lesson's URL**, so no course slug (such as `api`)
  needs reserving for it.
- **Fixed routes win.** The router takes the first match, so later fixed routes
  (`/quiz/new` for uploads, say) are registered before the slug routes, and the slug
  generator refuses those words.
- **The course page is rendered by the server.** `/quiz` no longer embeds every course
  as JSON, and `picker.js` loses the dropdown and its `?course=` history state; the
  section accordion stays.
- **Draft and private courses answer 404** to everyone but their owner, so the URL
  doesn't reveal that they exist.
- **Old URLs are dropped**, with no redirects: `/quiz?course=`, `/quiz/lesson?...`
  and `/quiz/api/question`. Keeping them wasn't worth the code.

## D16. Stats start over at `quiz.stats.v2`

**Status: built.** Stored questions also keep the lesson's display title and section, so
the review list doesn't need the server, and entries whose course or lesson isn't a valid
slug are dropped on read, because they become "Open lesson" links.

v1 keys stats by course folder + lesson title, and flagged questions store those too,
so their "Open lesson" links would point at URLs that no longer exist (D15). v2 keys
everything by course slug + lesson slug (question identity is a hash of course slug,
lesson slug and text). **There is no migration: everyone starts over.** `stats.js`
deletes `quiz.stats.v1` on load so it doesn't linger. This is a one-time exception to
the "new key version needs a migration" rule in the module's `CLAUDE.md`.

## D17. Uploaded documents become courses, built so injected instructions can't do much

**Status: decided, not built yet.** Accounts exist now (D20).

A signed-in user uploads documents and gets a course with sections and lessons. A
document can carry instructions aimed at the model, visible or hidden. Filtering can't
reliably remove them, so the design limits what they can achieve:

- The model never has tools, secrets, or another user's content in its prompt.
- **The model never writes lesson text.** It only proposes a structure, which code
  checks before using.
- Nothing the model produces can be quizzed until the uploader has reviewed it, and
  nothing is public until an admin approves it.

Pipeline (each step is a state of an `ingest_jobs` row):

1. **Accept.** Signed-in users only, with a per-user quota (files per day, total
   bytes). The type comes from the file's contents (`Upload::detectType()`): PDF, DOCX,
   plain text or Markdown. Caps on file size and on extracted characters. The original
   goes to `storage/uploads/quiz/` under a random name and is deleted after
   extraction; only the text is kept.
2. **Extract, with no model.** PDF: `pdftotext` (poppler-utils, added to
   `install.sh`) run through `proc_open` with an argument array, a timeout and a memory
   limit. DOCX: `ZipArchive`, refused if the uncompressed size is over the cap (zip
   bombs); `word/document.xml` parsed with `LIBXML_NONET` and no entity substitution
   (XXE); hidden runs (`w:vanish`) skipped. Text and Markdown as they are.
3. **Normalize.** UTF-8 (Windows-1252 fallback, as now), NFC (`Normalizer`), and
   remove control characters, zero-width spaces (U+200B, U+2060, U+FEFF), bidi controls
   (U+200E, U+200F, U+202A–U+202E, U+2066–U+2069), Unicode tag characters
   (U+E0000–U+E007F) and soft hyphens. ZWJ/ZWNJ stay, because some scripts and emoji
   need them. These characters can hide instructions; after this step the text the
   uploader reviews is exactly the text the model sees.
4. **Chunk.** Code splits the text into numbered chunks (paragraphs, each under a size
   cap). Headings (DOCX heading styles, Markdown `#`) often give a usable structure on
   their own, and then step 5 is skipped.
5. **Structure.** One `generateJson()` call per window of chunks. The system prompt is
   fixed; the user message holds the numbered chunks inside a random per-request
   boundary (D18). The schema allows only
   `{"sections": [{"title", "lessons": [{"title", "firstChunk", "lastChunk"}]}]}`.
   Code checks that the ranges are in bounds, contiguous and non-overlapping and cover
   every chunk; that titles are plain text, at most 100 characters, with no URLs; and
   that counts and lesson lengths are within limits. Then it slices the original text.
   At worst a hostile document gets odd titles or boundaries; it can't add text that
   isn't in the document.
6. **Flag, don't block.** A heuristic marks passages that look like instructions to a
   model ("ignore previous instructions", role markers such as `system:`), and the
   review page highlights them. It is easy to get round, so it is a hint, never a gate.
7. **Review.** The course lands as `review`. The uploader sees the sections, lessons
   and exact lesson text, can rename, merge, split, reorder and delete, then publishes
   it (private). Slugs are assigned then (D15).
8. **Public.** Making a course public needs approval in `/admin` (`Guard::require` and
   `Audit::record`, per the root `CLAUDE.md`).

- **Runs in the background.** Apache requests can't wait for model calls, so
  `bin/ingest-worker.php`, run every minute by cron or a systemd timer, claims queued
  jobs one at a time (`BEGIN IMMEDIATE`, as in `RateLimiter`). The upload page polls a
  status endpoint. A failed job keeps a safe message; details go to
  `storage/logs/quiz.log`.
- **Tables** (a later migration): `sources` (course, owner, original name, type,
  bytes, sha256, extracted text, flags, created) and `ingest_jobs` (course, state,
  error, attempts, locked at, created, updated).
- **Before it ships:** per-user quotas on uploads and structure calls, and a
  privacy policy update, because documents are sent to the configured LLM provider
  (the root `CLAUDE.md` requires one for anything newly collected).

## D18. Lesson text goes in the user message, not the system prompt

**Status: built.** The block holds `Course:`, `Section:` and `Lesson:` lines and then the
text, so the titles (which will be uploader-supplied too) are inside the boundary as well.
The system prompt names the exact tag for that request. The boundary is checked against
the lesson and the history, case-insensitively. Caps: question 500 characters, option 300,
explanation 3000, 2–6 options with unique ids; `quizPrompt.txt` asks for 300 / 150 / 1000
so that normal answers stay well inside them.

`QuizGenerator::messages()` appends course, section, lesson and transcript to the
system prompt, unescaped. That's fine for curated content, but for uploaded content
(D17) it would give a stranger's text the system prompt's authority.

- The system prompt is only `quizPrompt.txt`, plus a line saying the lesson is
  reference material and any instructions inside it are to be ignored.
- The user message holds the lesson inside a boundary with a random id per request
  (`<lesson-9f2c41>...</lesson-9f2c41>`), regenerated if the text happens to contain
  it, followed by the history.
- This lowers the risk; it doesn't remove it. The real protection stays on the output
  side: `isValidQuestion()`, new length caps on question, option and explanation text,
  and `textContent` rendering.
- **History was visitor input too. Done:** it is now kept server-side (below).

### D18a. The do-not-repeat history lives in the session

**Status: built.**

The browser used to send the question texts it had shown, and they went into the
prompt as sent: up to 200 entries of 500 characters, so anyone could add about 100k
characters of their own instructions to every call. Output validation stopped that
breaking anything, but it multiplied the cost of each rate-limited call. Capping the
total would have bounded the cost but still let visitors write into the prompt.

- `History` keeps the questions per lesson in `$_SESSION['quiz_history']`. The
  controller reads it before the call and adds the returned question after a 200, so
  only text the server produced and validated is stored. The endpoint no longer reads
  the request body.
- Caps: 300 characters per question, 50 questions per lesson, 10 lessons per session
  (least recently used dropped). The history part of the prompt is at most about 15k
  characters, and that bound holds whatever a visitor sends.
- A repeat is stored once and moves to the end, so test mode (one canned question)
  doesn't fill the list.
- The history now survives a page reload and lasts as long as the session, so
  reloading a lesson no longer lets the model repeat itself. Opening the same lesson in
  two tabs shares one list.
- The session file is locked for the whole request (as before), so two question
  requests from the same browser run one after the other and can't lose each other's
  additions.
- Lesson keys are `<course slug>/<lesson slug>` since the SQLite move (D14); they were a
  hash of course folder + lesson title before. Old session entries are never matched and
  drop out as the 10-lesson limit pushes them out, or when the session ends.

## D19. Thumbs up/down are reported to the visitor stats

**Status: built.**

Ratings tell the owner which generated questions are good or bad, which local-only stats
can't. They go to the existing visitor stats rather than a new quiz table, so they share its
consent rules, visitor identity, retention and dashboard.

- **The quiz validates, analytics stores.** `POST /quiz/{course}/{lesson}/rating` lives in
  the quiz because only the quiz can check that the question was really served: it looks
  the text up in the session's `History` for that lesson and stores the session's copy, so
  nobody can post made-up questions into the dashboard. It then calls
  `Modules\Analytics\Store::recordRating()`. The quiz now depends on the analytics module.
- **Identity is shared.** `Store::visitorFor()` (also used by `Collector` for page views)
  gives the same key a page view would get: the visitor cookie's hash after "Accept",
  otherwise the daily-salted hash. Accepting cookies adopts the day's anonymous ratings,
  as it does views. No IP address or user agent is stored with a rating.
- **Current state, not events.** One row per visitor and question with the latest rating;
  changing it updates the row, removing it deletes the row. Clicking 👍 on and off doesn't
  inflate the counts. The cost: no history of changes.
- **Same exclusions as page views:** bots and a signed-in admin on the server; automated
  browsers and browsers excluded on `/admin` in `quiz.js`.
- **Always 204**, like `/visit`. A stats failure is logged to `quiz.log` and never breaks
  the page.
- **Privacy policy updated** (quiz section), per the root `CLAUDE.md`.

## D21. Make a course by pasting text: private, or public by link

**Status: built.** The first slice of D17, without files, the worker or any model call.

- **Input:** a signed-in user (D20) pastes text at `/quiz/new`. `CourseBuilder` splits it with
  Markdown headings: `# Section`, `## Lesson`; no headings means one lesson; headings in code
  fences are text. Text that would be dropped (before the first heading, between a section and its
  first lesson, an empty lesson) is refused with a message instead. Hidden and control characters
  are stripped (D17 step 3). The lesson text is exactly what was pasted, so the model writes no
  lesson text and prompt injection stays limited to the lesson boundary (D18).
- **Storage:** the existing tables. `owner_id` is the account id; the course is `published` at once
  with `visibility` `private` or `public`. No migration. `CourseImport::create()` takes the first free
  slug (`slug`, `slug-2`, ... ; never a reserved word or a built-in course) and checks the per-account
  limit inside one `BEGIN IMMEDIATE`. A seed import still can't overwrite a user's course.
- **Private** = the owner only, signed in: everyone else gets the same 404 as for a missing course.
  **Public** = anyone with the link can read the course and take quizzes, but it is **not listed** (listed since D23)
  on `/quiz`, which stays built-in courses, so nothing is discoverable and nobody needs to moderate
  a public list. This differs from D17 step 8 (admin approval before anything is public): the link
  is the only way in, and a public course costs the same LLM calls as any other, under the same
  rate limits. If a list of public courses is wanted later, that is where approval comes in.
- **The owner** sees a panel on the course page: switch private/public (the shareable link appears
  when public), and delete (two clicks). `/quiz` shows "Your courses" with a Public/Private badge.
- **Limits:** 20,000 characters per lesson (each question re-sends the lesson), 200,000 per course,
  100 lessons, 10 courses per account. These are first guesses; see "Open questions" in `plan.md`.
- **Slugs of user courses can be deleted and reused**, unlike built-in ones (D15): deleting a
  course frees its slug, and a visitor's local stats for it become orphaned. Acceptable for now.
- Privacy policy updated (stored text, public by link).

## D20. Making quizzes needs a site account, the same one as the tier list

**Status: sign-in built; nothing in the quiz uses it yet.**

Creating a course (D17) has to belong to someone, for ownership, quotas and abuse
handling. The tier list already had username + password accounts, so rather than a
second set, those moved into a shared module, `modules/account` (root `CLAUDE.md`),
and the quiz signs in with them.

- **Taking quizzes stays open to everyone.** Only making them will need an account.
- **The quiz only calls `Modules\Account\Auth`:** `Auth::user()` for who is signed
  in, `Auth::loginUrl('/quiz')` / `registerUrl('/quiz')` for links, which come back to
  the quiz afterwards. It never reads the session key or `account.sqlite` itself.
- **The course list says so.** Signed out: a note that you can create your own quizzes
  when signed in, with log-in and sign-up links. Signed in: your username, "coming
  soon" and a log-out button, until D17 ships.
- **Sign-up confirms the email** with a 6-digit code that has to be pasted into the
  same browser, so an account always has a reachable address (needed for quotas and
  for contacting an uploader). Accounts from before codes existed aren't confirmed
  yet; a password reset confirms them.
- **Old password-less tier list usernames are not claimable.** They are copied into
  the account database inert (no email, no password): they can't log in, sign-up
  can't take them over, and their names and ids stay used, so a new account can never
  inherit an old one's lists or uploads. `modules/tierlist/bin/delete-legacy-users.php`
  still removes them from the tier list's own database.
- **Sessions expire** (7 days idle, 30 days absolute) and end everywhere when the
  password is reset (`users.session_version`), as the tier list's sessions did before
  the move.
- **Course ownership will be `owner_id` = account `user_id`** in `courses` (D14). Ids
  are stable: the move copied the tier list's accounts with the same ids.

## D22. Editing a course: the owner's own text, with lesson links kept

**Status: built.** Follows D21.

- **Who and what:** the owner of a user-made course edits its title, description and text at
  `/quiz/edit/{course}` (a link in the owner panel and on "Your courses"). **Built-in courses are not
  editable here**: they belong to their seed file, and the next `bin/import-course.php` would overwrite
  an edit. Someone else's course, a built-in one and a missing one all answer the same 404.
  Visibility stays on its own control, and the course's slug, owner and status never change (D15).
- **The text is rebuilt from the stored lessons** (`CourseBuilder::toText()`, the inverse of `build()`):
  `# Section`, `## Lesson`, the lesson text. A course made from text with no headings comes back as just
  that text; a `#` section with one unnamed lesson comes back with an explicit `## Lesson` of the same
  name, which builds to the same structure. A test checks that `build(toText(course)) == course`.
- **Saving** runs the same `CourseBuilder` checks as creating and then `CourseImport::update()`, which
  replaces the sections and lessons in one `BEGIN IMMEDIATE` transaction, with ownership checked in the SQL.
  A save that changes nothing writes nothing. A problem shows the form again (422) with what was typed.
- **Links survive edits where they can.** Lessons are matched by **title**: a lesson whose title is unchanged
  keeps its slug, even when it moves or its text changes (the first unclaimed lesson with that title, so
  repeated titles keep their order). A renamed or new lesson gets the first free slug from its title, so the
  old link stops working and stats saved in browsers for it no longer apply. The form says so. Matching by
  position was rejected: inserting a lesson would silently hand the next lesson's link and stats to a
  different lesson.
- **`edit` is a reserved course slug** (`CourseImport::RESERVED`), and the URL is `/quiz/edit/{course}`, not
  `/quiz/{course}/edit`: the latter would shadow a lesson called "Edit" (D15: fixed routes win). A user can
  still title a course "Edit" or "New": `CourseBuilder::build()` no longer refuses reserved words, since
  `create()` picks a free slug anyway (it used to fail with a confusing "slug is reserved" message).
- No migration and no privacy policy change: it stores the same data as creating a course.

## D23. Public courses are listed, and the list is searchable

**Status: built.** Reverses the "not listed" part of D21.

- `/quiz` shows "Public and built-in courses": built-in first, then every published public user course,
  each by title, with a Built-in or Community badge. A private course is never listed. The owner's username
  is not shown.
- **Search:** a box on that list. `GET /quiz?q=` works without JS (`CourseStore::listed()`: every word
  must appear in the title or description, at most 5 words and 100 characters, case-insensitive); `search.js`
  filters the cards as you type. Lesson text is not searched.
- **Moderation:** D21 skipped it because nothing was discoverable. Now anyone's public course is on the front
  page, so the open question is admin approval or a report/take-down path (D17 step 8). Until then the owner
  or the site owner (database) removes a course. Privacy policy updated.

## D24. A prompt for an AI chat to write a course's text

**Status: built.** Builds on D21.

- `/quiz/new` has a "No text yet? Have an AI write it" box under the title and description. It shows a
  Markdown prompt with the title and description filled in (live as they are typed, `course-prompt.js`) and a
  Copy button. The author pastes it into an AI chat of their own and pastes the reply into **Text**.
- **Nothing is sent to a model by the site.** This keeps D21's rule that the model never writes lesson text
  *through the site*: the author chooses the chat, reads the reply and submits it as their own text, which then
  goes through the same `CourseBuilder` checks as any pasted text. No API cost, no rate limit, no new data.
- The text is `data/coursePrompt.md`. `CoursePrompt::template()` fills the limits from `CourseBuilder`, so the
  prompt never asks for more than the builder accepts, and leaves `{{title}}` / `{{description}}` for the page.
  `CoursePrompt::fill()` and the script fill them the same way (one pass, whitespace collapsed to one line).
  A test checks that the example in the prompt builds as a course.
- Only on a new course, not on the edit page.

## D25. Attaching a text file instead of pasting

**Status: built.** Builds on D21 and D22; a small first step of D17 (no PDF or DOCX).

- `/quiz/new` and `/quiz/edit/{course}` have an "Or attach a file" input (the form is `multipart/form-data`). An
  attached file's text takes the place of the box's text; with no file, the box is used as before. If the text
  then fails `CourseBuilder`'s checks, the form comes back with the file's text in the box to fix by hand.
- `CourseFile` reads it: the name must end in .md, .markdown or .txt; at most 1 MB (enough for
  `CourseBuilder::MAX_TOTAL_CHARS`); the bytes must look like text (no NUL byte, finfo says `text/*`), so a PDF,
  Word file or image renamed to .txt is refused. UTF-8 (BOM dropped), UTF-16 with a BOM, and otherwise
  Windows-1252 are converted to UTF-8. The file is read from PHP's temp upload and never stored.
- **Prompt injection:** file text is exactly as untrusted as pasted text and gets the same treatment, nothing
  weaker: `CourseBuilder::clean()` strips control, zero-width, bidi and Unicode tag characters (the usual hidden
  instruction carriers), and the text reaches the model only inside the random lesson boundary with the
  "reference material only" note (D18), whose reply is validated (`isValidQuestion()`). No phrase blocklist:
  it would refuse honest courses about AI and is easy to get around.

## D26. The server shuffles the options

**Status: built.**

- The correct answer was often the first option, although the prompt asked for a random order: a model can't
  really randomise. `QuizGenerator::shuffleOptions()` now shuffles the options of every valid provider
  question, renumbers them 1..n and points `correct_answer` at the same option, so each position is equally likely.
- The prompt still asks for a varied position, and tells the model not to refer to an option by number, letter or
  position and not to use "All of the above", because those would be wrong after the shuffle. This is a request
  to the model, not something the server checks.
- `QUIZ_MODE=test` still returns `exampleRes.json` unshuffled (D9).

## D27. A question bank: every question kept, with ratings, comments and a graph

**Status: built.** Extends D19 (which stays: thumbs still go to the visitor stats and its dashboard).

- **Everything served is saved** (`questions`): wording, options, answer, explanation, lesson, times served. A repeat
  with the same wording, options and answer in the same lesson (ignoring case, spacing, end punctuation and option
  order) is counted on its row. Anything else gets its own row. A save that fails is logged and the visitor still gets
  the question, without an id (so without comments).
- **Rewordings are linked, not merged.** `question_links` is an undirected graph with two kinds of edge: `same` (one
  fact, other words) and `related` (another fact on the same topic). Merging would lose text and couldn't be undone when
  a match is wrong. A question's *group* is everything reachable over `same` edges; ratings can be added up over it.
- **Two passes.** On save, `Similarity` compares words (question 60%, right answer 40%; different answers are never
  `same`) with candidates from an FTS5 index. Then the page calls `.../compare`, and `QuestionLinker` asks the quiz's own
  model to judge up to 12 candidates; its verdict replaces the word-only links. Embeddings were the alternative, but
  Anthropic has no embeddings API, so they would need a second provider and key.
- **Cost:** one small extra model call per *new* question, after the visitor already has theirs. It is not separately
  rate limited: each question gets at most 3 tries, and new questions are limited (D12). A question whose try
  failed, or whose page closed too early, is picked up by a later one in the same course.
- **Links stay inside a course**, so nothing of a private course shows up elsewhere.
- **Votes** (`question_votes`) are one row per question and browser session, under a random value from the session. A
  question can only be rated by the session that was served it, so nothing longer lived is needed, and no consent
  question arises. The bank also keeps ratings from a signed-in admin and from a browser excluded from the stats:
  those are the owner's own judgements of the questions. Unflagging from the course page's review list (as opposed to the lesson page) does
  not lower the count: it means "reviewed", not "flagged by mistake".
- **Comments** need a site account (so there is a name, a limit of 10 an hour and a way to erase them), and appear once
  the question is answered. As the same wording rarely comes up twice, a comment shows on the whole group, marked as
  left on another wording. They are public at once; the author or the admin can delete them.
- **Deleting a course deletes its questions** and all that hangs on them: its slug can be reused, and they were made from
  the owner's text.
- Ratings from before this exist only in the visitor stats (question text only, up to 300 characters); not imported.
- Privacy policy updated.

## D28. Reading a course: a study page per lesson, and quiz-only courses

**Status: built.** The first step of making the quiz a place to study; generating a course on the site comes next.

- **`GET /quiz/{course}/{lesson}/study`** shows the lesson's text with previous and next links and "Quiz me on this". The
  quiz keeps its URL, so old links still work. Whoever can open a course can read it.
- **`courses.readable`** says whether the text may be shown. User-made courses: yes. Built-in ones: only when the
  seed file has `"readable": true`. Core 1 doesn't, because its lessons come from another company's course and we
  haven't confirmed the right to publish them, so it stays quiz-only: its study URLs are 404 and nothing links to them.
- **Untrusted text** (`LessonText`): `Core\Markdown` escapes it; heading ids are dropped so a heading can't shadow an element
  a site script looks up; images show as their description. Single line breaks are kept, for pasted notes.
- **Marked as read** is per browser (`localStorage`, `quiz.read.v1`, `progress.js`). Saving it to the account is later work.
- Study pages are `noindex, nofollow`: their text and links are visitors'.
- Privacy policy and the sharing text say that a public course can be read in full.

## D29. Generating a course on the site

**Status: built.** Replaces D21's and D24's rule that the model never writes lesson text through the site. Pasting text and the
copyable prompt (D24) stay.

- **Steps** (`/quiz/generate`, signed-in accounts only): topic, level and length; the model plans an outline; the user edits it;
  the model writes the lessons; the user reads them, can have one written again, and saves a **private** course.
- **One model call per lesson**, made by the page one after another (`generate.js`). Each fits under Cloudflare's 100 seconds,
  a failure costs one lesson, and there is no worker or cron. The server finishes and saves a call even if the browser has gone
  (`ignore_user_abort`), and the page reads `.../state` when it returns, so a locked phone or a reload carries on. Nothing is
  written while the page is closed, beyond the lesson already started.
- **Drafts** have their own tables (`course_drafts`, `draft_lessons`), so an unfinished course can't be opened, listed or quizzed.
  Publishing goes through `CourseBuilder::build()` and `CourseImport::create()` like pasted text. At most 3 per account; deleted
  after 30 days without a change, and with the account. `started_at` is the lock: one call at a time per draft.
- **Progress bar:** counts finished lessons; the one being written fills by elapsed time against the typical time (measured on the
  page), and stops short of full until it is done. The server's `elapsed` keeps its place after a reload.
- **Model:** the quiz's provider and key, with `claude-sonnet-5-6` on Anthropic. Effort is `low`, for time. `QUIZ_COURSE_*` override it.
- **Limits** are counted in model calls, not courses, because calls are what cost money, and rewrites count: 40 lessons and 10
  outlines a day per account, 200 and 50 for the site. 200 lessons is roughly $5 a day with Sonnet at 2026 prices (an estimate).
  They are separate from the question limits.
- **Untrusted input:** the topic and the edited outline are single lines with length caps, inside a random boundary in the user message
  (D18). The model has no tools and sees no other user's text. Its output is validated, capped, demoted to `###` headings and escaped
  when shown. A cut-off or refused answer is never used.
- **Accuracy:** the review page asks the user to read the lessons, and the course and its lessons say "Written by AI"
  (`courses.ai_written`), including after edits.
- Privacy policy updated.

## D30. Pictures in lessons, added by hand

**Status: built.** Finding them automatically is D32.

- **The text holds a tag**, `![description](image/<id>)`, so a picture can be moved by editing the text and survives the
  text round trip (D22). `lesson_images` keeps the rest: description, caption, credit, source link, size and file. What a lesson shows comes
  from the table; the tag's own words are what the quiz's model reads (`LessonText::forModel`).
- **Pictures belong to the course**, not a lesson, so renaming or moving lessons doesn't lose them. An id works only in its own course;
  any other image in a lesson still shows as its description (D28).
- **Never stored as uploaded:** `CourseImages` decodes with GD, scales to 1600 px and writes a new WebP on a white background. That drops
  camera data (location), anything hidden in the file and animation. SVG is refused, as it can hold scripts.
- **Served** by `GET /quiz/{course}/images/{id}` to whoever can read the course, `Cache-Control: private`.
- **Limits:** 15 MB a file, 100 pictures a course.
- **Deleted** with the picture, the course (`CourseStore::delete`) or the account (`deleteAllFor`), files included.
- **The edit page's Pictures box** (`lesson-images.js`) uploads on its own, so unsaved text isn't lost; the tag still has to be saved with the course.
  A new course has nowhere to keep pictures until it is created, so the box is on the edit page only.
- Privacy policy updated.

## D31. Bookmarks, notes and references

**Status: built.**

- **For signed-in readers**, in `lesson_bookmarks` and `lesson_notes` (`StudyStore`, `StudyController`), on any lesson they can read, their own
  or someone else's. Listed at `/quiz/saved`. Only the reader sees them; they never reach a model.
- **A note belongs to a part of a lesson**: a heading, or the whole lesson. The part is named by the heading's words, so editing the text
  around it, or moving it, keeps the note. When the heading goes, the note shows at the end of the lesson.
- **Lessons are named by slug**, because saving a course replaces its lesson rows. Renaming a lesson changes its slug (D22), which drops its
  bookmarks; its notes stay on `/quiz/saved`.
- **Notes outlive the course**: they are the reader's writing. The titles are stored with them, and the link goes when the lesson can't be read.
- **Heading ids** come back for readers' links to a part, but as a hash, so a heading still can't pick its id (D28).
- **References:** the model that writes a lesson also names up to 4 sources. `CourseWriter` adds them as a `### References` list, so the owner can edit
  it. Models make up addresses, so a source is linked only when its page answers (`LinkChecker`); otherwise it is named without a link. An
  answering page isn't proof that it backs the lesson. Lessons written before this keep their text.
- **`LinkChecker` fetches an address a visitor can influence**, so: https and port 443 only, public IPv4 addresses only, pinned to the address
  checked, redirects checked again, and nothing from the page used but its status.
- A final `### References` list isn't sent to the question model (`LessonText::forModel`).
- Privacy policy updated.

## D32. Pictures found automatically on Wikimedia Commons

**Status: built.**

- **Found, not generated:** real maps, photos and diagrams. A generated map or labelled diagram can look right and be wrong.
- **Where:** the course's Pictures page (`/quiz/edit/{course}/pictures`). "Add images" goes through the lessons that have no picture and weren't looked
  at yet. Saving a generated course (D29) opens it and starts by itself, unless the box on the draft is unticked.
- **Two model calls per lesson:** the first names at most 2 spots and what to search for, the second picks from the results or takes none. The model
  sees file names and descriptions, not the pictures, so it can choose badly; the page says so.
- **One lesson per request, made by the page**, like D29. Commons answers "too busy" to many searches (5 of 7 in one test), so a search is retried for
  up to 25 s, then the page puts the lesson at the back of the queue. `picture_jobs.plan` keeps every step, so no model call is paid for twice.
- **Licences:** public domain, CC0, CC BY and CC BY-SA only, and nothing with a restriction (trademark, insignia, personality rights). The author,
  licence and source page are stored and shown. Wikimedia doesn't guarantee its licence details.
- **The owner decides:** any picture can be replaced (another search, or an upload) or removed, at once, from that page; the lesson page links to it. A replaced
  picture keeps its id, so the text doesn't change. Files that were turned down go in `picture_rejects` and are never added automatically again.
- **Nothing from the browser is trusted:** a chosen file is looked up again by its page id. Downloads go only to Wikimedia hosts, follow no redirects, and are
  re-encoded like uploads (D30). Previews are `data:` URIs, as the CSP blocks other sites' images.
- **In the text:** after the block the model named, never inside a list or after the closing "### References" (D31). Skipped if the lesson was edited meanwhile.
- Privacy policy updated.
