# Spec

Behaviour of Infini Quiz as ported from `venabar.com-MVC`. Items marked
**(changed)** differ from the original; see `decisions.md`.

## Content model **(changed: courses moved from files to SQLite, D14)**

- A **course** has a `slug`, `title`, `description`, `status`, `visibility` and an
  optional `owner_id` (`NULL` for built-in courses; the account id for a course a user made, D21). Tables `courses`, `sections`, `lessons` in `storage/db/quiz.sqlite`.
- A **section** has a `position` (1..n in the course), `title` and `description`.
- A **lesson** has a `slug`, `title`, `position` (1..n across the whole course, so the
  numbers match the original course), the lesson text (`content`, UTF-8) and a SHA-256 of
  it. Titles are stored without numbers; the UI numbers sections and lessons from
  `position`.
- Built-in courses are seed files `data/seed/<slug>.json`, loaded by
  `bin/import-course.php` as published and public. Slugs come from the file and never
  change.
- A course is **visible** to a viewer when it is published, has at least one lesson and is public,
  or private and owned by that viewer. Anything else answers 404, as if it didn't exist. Only built-in
  courses are **listed** on `/quiz`.
- Shipped: **CompTIA A+ Core 1** (`comptia-a-plus-core1`, 22 sections, 126 lessons).
  Core 2 had an empty manifest and is not shipped until it has content (`plan.md`).

## Routes **(changed: one URL per course and lesson, D15)**

| Method | Path | Behaviour |
|---|---|---|
| GET | `/quiz` | Course list. Listed on `/projects`, not in the nav. |
| GET, POST | `/quiz/generate`, `/quiz/generate/{draft}...` | Generate a course (D29). Signed in; someone else's draft is 404. |
| GET | `/quiz/{course}` | One course: its sections and lessons. 404 if not visible. |
| GET | `/quiz/{course}/{lesson}` | Quiz page for one lesson. 404 if not visible. |
| GET | `/quiz/{course}/{lesson}/study` | The lesson's text to read (D28). 404 if not visible or the course is quiz-only. |
| POST | `/quiz/{course}/{lesson}/question` | No body needed (one sent is ignored). Returns one question as JSON. |
| POST | `/quiz/{course}/{lesson}/rating` | Body `{"question", "rating": "up" \| "down" \| null}`. Reports a thumbs up/down to the visitor stats. Always 204. |

Slugs match `[a-z0-9]+(-[a-z0-9]+)*`, at most 80 characters; anything else is 404 at the
router. `/quiz/{course}/{lesson}/question` errors: 404 unknown or hidden lesson, 405 not
POST, 419 missing or wrong CSRF token (site-wide check), 429 rate limited (with a
`Retry-After` header and `retry_after` seconds in the body), 502 provider failure or
invalid model output, 500 server not configured. Error bodies are `{"error": "..."}`.
The old URLs (`/quiz?course=`, `/quiz/lesson?...`, `/quiz/api/question`) are gone, with
no redirects.

## Making a course (D21)

- `GET /quiz/new` (signed in; otherwise it goes to log in and comes back): title, optional
  description, the text, and Private or Public. `POST /quiz/new` builds the course and goes to its
  page; a problem shows the form again (422) with what was typed.
- The text is split by headings: `# Section`, `## Lesson`. No headings: one lesson. Limits: 20,000
  characters a lesson, 200,000 in all, 100 lessons, 10 courses per account.
- **Private**: only the owner can open it (404 for anyone else). **Public**: anyone with the link
  `/quiz/<slug>`; not listed on `/quiz`. The slug comes from the title (`-2`, `-3` if taken).
- On their course's page the owner can switch private/public (`POST /quiz/{course}/visibility`),
  copy the link when public, and delete it (`POST /quiz/{course}/delete`). `/quiz` lists "Your courses".

## Course list and course page

- `/quiz`: a card per visible course (title, description, section and lesson counts),
  "No courses yet" when there are none. Under the intro, a sign-in note. Signed out:
  "You can create your own quizzes when you're signed in with an account." with Log in
  and create an account links (site accounts, `/account/login?next=/quiz`). Signed in:
  "Signed in as <name>." with a Log out button, then "Your courses" (each with a Public or Private badge)
  and a "Make a course" button.
  Taking quizzes never needs an account (`decisions.md` D20).
- `/quiz/{course}`: the course title and description, a link back to all courses, this
  course's stats panel and review list (below), and one collapsible row per section,
  titled `Section N: <title>`. Rendered by the server;
  the rows are `<details>`, so they open without JavaScript **(changed: was a dropdown
  that built the list in JS from embedded JSON)**.
- Each lesson is a link, `N. <title>`, that opens its quiz in a new tab.

## Quiz page

- Shows `N. <lesson title>`, then `<course> · Section N: <section> · All lessons` (a link
  back to the course page) **(changed: new)**, then a loading bar while a question loads.
- A question shows the question text and four options numbered `1.`–`4.`.
  Clicking an option selects it (highlighted).
- **Submit** with an option selected shows "Correct!" or "Incorrect." and the
  explanation, then hides Submit. Submit with nothing selected does nothing **(changed: it used to throw)**.
- **Next** loads another question. The server remembers the questions already asked
  for this lesson (see Prompt), so reloading the page doesn't start the list over.
- If a request fails, the error is shown and Next stays available to retry
  **(changed)**.

## Question format

Enforced with `data/responseSchema.json` (sent to the provider as structured output) and
re-checked server-side:

```json
{
  "questionText": "string",
  "options": [{ "id": 1, "optionText": "string" }],
  "correct_answer": 1,
  "answerExplanationText": "string"
}
```

`correct_answer` must equal one option's `id`, option ids must be unique, there must be
2–6 options, and no text may be blank or longer than its cap: question 500 characters,
option 300, explanation 3000 (`QuizGenerator::MAX_*`). The prompt asks for 300 / 150 /
1000. **(changed: new checks; the caps are from D18.)** Anything else is a 502.

The server then shuffles the options, renumbers them 1..n and updates `correct_answer` to match, so the
correct answer is equally likely in every position **(changed, D26: the order used to be the model's)**.

## Prompt

- System: `data/quizPrompt.txt` plus one line naming the boundary tag and saying the
  lesson is reference material whose instructions are to be ignored. No lesson text or
  titles **(changed, D18: they used to be appended to the system prompt)**.
- User: the lesson inside a boundary tag with a random id per request,
  `<lesson-9f2c41>` ... `</lesson-9f2c41>` (re-rolled if the text happens to contain it):
  `Course:`, `Section:` and `Lesson:` lines, a blank line, then the lesson text. After the
  closing tag: `Begin!` for the first question, otherwise a `<history>` list of `<q>`
  entries plus "Do not repeat any of the questions listed in the history."
- The course, section and lesson come from the database, selected by the route's slugs;
  nothing from the request goes into the prompt.
- History: kept server-side in the visitor's session (`History`, session key
  `quiz_history`, one list per `<course slug>/<lesson slug>`), never taken from the request **(changed: the browser used to send
  it, and it went into the prompt as sent)**. Only question texts the server returned
  are stored: trimmed, each capped at 300 characters, a repeat stored once, the most
  recent 50 per lesson, for at most 10 lessons per session (the least recently used
  lesson is dropped first). It lasts as long as the session.
- Provider and model come from `QUIZ_MODEL_PROVIDER` and `QUIZ_MODEL` **(changed: was
  OpenAI only)**. Defaults: `openai` / `gpt-4o-mini`, or `anthropic` /
  `claude-haiku-5-5`. Output limit 10000 tokens.

## Modes and config

- `QUIZ_MODE=test`: returns `data/exampleRes.json` for every lesson, no API call.
  **(changed: was `APP_MODE`, renamed because barrven.com has its own `APP_*` keys.)**
- Anything else: calls the provider with `QUIZ_API_KEY`. Without a key the API
  answers 500 "The quiz generator is not configured (set QUIZ_API_KEY)." An unknown
  `QUIZ_MODEL_PROVIDER` answers 500 naming the supported ones.
- `QUIZ_MODEL_PROVIDER`: `openai` (default) or `anthropic`. Case-insensitive.
- `QUIZ_MODEL`: optional model id; empty means the provider's default.
- OpenAI is asked for `json_schema` structured output. Anthropic is offered one tool
  whose input schema is the response schema (`tool_choice: auto`); the tool input is
  the answer, and JSON found in a text reply is accepted as a fallback.
- A failed provider call answers 502 with "The <provider> API request failed with
  status N." The provider's message is logged to `storage/logs/quiz.log`, and also
  shown in the response when `APP_DEBUG` is on.
- With `QUIZ_MODE=test` the lesson page shows a notice that questions are canned.

## Stats, ratings and review flags

Kept in the browser's `localStorage` under `quiz.stats.v2` **(changed: new, the original
only had a `todo: log result`)**. Only thumbs up/down also go to the server (see "Ratings
in the visitor stats" below); nothing else is sent. Clearing site data, or another browser
or device, starts from zero. Lessons are identified by course
slug + lesson slug. `quiz.stats.v1` (keyed by course folder + lesson title) was not
migrated; it is deleted on load (D16).

- **Quizzes:** one visit to a lesson page in which at least one question was answered.
  More answers in the same visit don't add a quiz; opening the lesson again does.
- **Answered / Correct:** questions submitted, and how many were right, with a percentage.
  Submit with nothing selected counts nothing. Counted per lesson as well as overall.
- **Thumbs up / down:** buttons under each question. One rating per question; clicking
  the active one clears it.
- **Flag for review:** a toggle under each question. Flagged questions keep the whole
  question (options, correct answer, explanation, lesson, how you answered, rating).
- A question's identity is a hash of course slug, lesson slug and question text, so the
  same question shown again shows its saved thumb and flag. Stored questions whose course
  or lesson isn't a valid slug are dropped on read (they become links).
- Only rated or flagged questions are stored, at most 500 (the oldest un-flagged are
  dropped first; flagged ones never are).
- **Lesson page:** a line "This lesson: N answered · C correct (P%)".
- **Course page:** a stats panel (Quizzes, Answered, Correct, Good, Bad, Flagged) for that
  course only, added up from its lessons, that appears once there is anything to show (when
  something is flagged, the Flagged box is a link that scrolls down to the list); a
  "Flagged for review" list of that course's flagged questions (expand a question for the
  options, correct answer and explanation; Unflag; Open lesson); and "Reset stats", which
  erases that course's counts, ratings and flags and leaves other courses alone (two
  clicks, to avoid accidents). The panel refreshes when stats change in another tab.
  **(changed: was one panel for everything on `/quiz`.)**
- If storage is blocked or full, stats work in memory for that page view.

## Ratings in the visitor stats

Every thumbs up, thumbs down or removal is also posted to
`/quiz/{course}/{lesson}/rating` and kept in the site's visitor stats
(`modules/analytics`, table `quiz_ratings`), shown on `/admin` as "Quiz ratings"
**(changed: new, D19)**.

- Counted only for a question this session was served for that lesson (`History`), so a
  made-up question is ignored. The stored text is the session's copy (at most 300
  characters), not the browser's.
- One row per visitor and question, holding the latest rating; a removal deletes it.
  The visitor key is the same one page views use: the visitor cookie's hash after
  "Accept", otherwise the daily-salted hash (so without cookies a change on another day
  counts as another rater). No IP address or user agent is stored with ratings.
- Not counted: bots, a signed-in admin, automated browsers and browsers excluded with the
  button on `/admin` (the last two are skipped in `quiz.js`, as `visit.js` does). The
  endpoint answers 204 whatever happens, and a stats failure is logged, never shown.
- Kept for `Store::RETAIN_DAYS`, like page views.

## Rate limiting

Every question costs an LLM call, so live requests are capped **(changed: the
original had no limit)**:

- **Per visitor:** `QUIZ_LIMIT_PER_HOUR` requests in any rolling hour (default 30).
- **Everyone together:** `QUIZ_LIMIT_PER_DAY` requests in any rolling 24 hours (default 300).
- `0` turns a limit off. Test mode (`QUIZ_MODE=test`) is never limited.
- Only calls that would reach the provider count. Unknown lessons, a missing key and
  CSRF failures don't. A call that is let through counts even if the provider then
  fails. Blocked calls are not recorded.
- Over a limit the API answers 429 and the quiz page shows "You've reached the
  hourly limit..." or "The daily limit... has been reached" with a wait time. Next
  stays available.
- A visitor is identified by IP. Behind Cloudflare the real IP comes from
  `CF-Connecting-IP`, believed only when the connection is from a Cloudflare range
  (see `ClientIp.php`); otherwise `REMOTE_ADDR` is used.
- Requests are stored in `storage/db/quiz.sqlite` (`quiz_requests`) as a SHA-256 of
  the IP plus a timestamp. Rows older than 24 hours are deleted on each attempt.

## Look and feel

Uses the site's header, colour themes and shared components (`.btn`, `.field`,
`.card`, `.card-grid`). The original's own light/dark toggle is gone; the site's theme
picker covers it.

## Security

- The site-wide CSP and security headers apply (`script-src 'self'`).
- Every POST carries the session's CSRF token (via `site.postJson`) and is
  rejected otherwise **(changed: the original had no CSRF protection)**.
- Request values never reach a file path: lessons are looked up by slug in SQLite
  **(changed)**.

## Not in scope (not in the original either)

Accounts, stat tracking, saved history, follow-up chat, uploads, course
generation. See `plan.md`.
