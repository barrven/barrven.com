# Spec

Behaviour of Infini Quiz as ported from `venabar.com-MVC`. Items marked
**(changed)** differ from the original; see `decisions.md`.

## Content model

- A **course** is a manifest `data/courses/<name>.json`:
  `name`, `folder`, `description`, `sections[]`.
- A **section** has `title`, `description`, `subSections[]` (lesson titles).
- A lesson title starts with its number: `"12. What Is a CPU"`. The number is
  the transcript file `data/courses/<folder>/<number>.txt`.
- Shipped: **Comptia A+ Core 1** (22 sections, 126 lessons). **Comptia A+ Core 2**
  is an empty manifest (no sections, no transcripts yet).

## Routes

| Method | Path | Behaviour |
|---|---|---|
| GET | `/quiz` | Course picker. Listed on `/projects`, not in the nav. |
| GET | `/quiz/lesson?course=<folder>&detail=<lesson title>` | Quiz page for one lesson. 404 if the pair is not in a manifest. |
| POST | `/quiz/api/question?course=&detail=` | No body needed (one sent is ignored). Returns one question as JSON. |

`/quiz/api/question` errors: 404 unknown lesson, 405 not
POST, 419 missing or wrong CSRF token (site-wide check), 429 rate limited (with a
`Retry-After` header and `retry_after` seconds in the body), 502 provider failure or
invalid model output, 500 server not configured. Error bodies are
`{"error": "..."}`. **(changed: routes moved under `/quiz`.)**

## Picker page

- Under the intro, a sign-in note. Signed out: "You can create your own quizzes when
  you're signed in with an account." with Log in and create an account links (site
  accounts, `/account/login?next=/quiz`). Signed in: "Signed in as <name>. Making your
  own quizzes is coming soon." and a Log out button. Taking quizzes never needs an
  account.
- A course dropdown, built from the manifests **(changed: was hard-coded)**.
- Choosing a course writes `?course=<folder>` to the URL (history entry, no reload) and
  lists its sections. The selection is restored from the URL on load and on back/forward.
- No course: nothing listed. A course with no sections: "No sections in this course".
- Each section is a collapsible row, titled without its `Book Chapter N - ` prefix.
- Each lesson is a link that opens the quiz in a new tab.

## Quiz page

- Shows `Section › Lesson` **(changed: new)**, then a loading bar while a question loads.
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

`correct_answer` must equal one option's `id` **(changed: new check)**.

## Prompt

- System: `data/quizPrompt.txt` followed by `<course>`, `<section>`,
  `<detail>` and `<transcript>` tags. Section and detail come from the manifest,
  not the request **(changed)**.
- User: `Begin!` for the first question. Otherwise a `<history>` list of
  `<q>` entries plus "Do not repeat any of the questions listed in the history."
- History: kept server-side in the visitor's session (`History`, session key
  `quiz_history`), never taken from the request **(changed: the browser used to send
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

Kept in the browser's `localStorage` under `quiz.stats.v1`; nothing is sent to the
server **(changed: new, the original only had a `todo: log result`)**. Clearing site
data, or another browser or device, starts from zero.

- **Quizzes:** one visit to a lesson page in which at least one question was answered.
  More answers in the same visit don't add a quiz; opening the lesson again does.
- **Answered / Correct:** questions submitted, and how many were right, with a percentage.
  Submit with nothing selected counts nothing. Counted per lesson as well as overall.
- **Thumbs up / down:** buttons under each question. One rating per question; clicking
  the active one clears it.
- **Flag for review:** a toggle under each question. Flagged questions keep the whole
  question (options, correct answer, explanation, lesson, how you answered, rating).
- A question's identity is a hash of course, lesson and question text, so the same
  question shown again shows its saved thumb and flag.
- Only rated or flagged questions are stored, at most 500 (the oldest un-flagged are
  dropped first; flagged ones never are).
- **Lesson page:** a line "This lesson: N answered · C correct (P%)".
- **Picker page:** a stats panel (Quizzes, Answered, Correct, Good, Bad, Flagged) that
  appears once there is anything to show, a "Flagged for review" list (expand a question
  for the options, correct answer and explanation; Unflag; Open lesson), and "Reset stats"
  (two clicks, to avoid accidents). The panel refreshes when stats change in another tab.
- If storage is blocked or full, stats work in memory for that page view.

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

Uses the site's header, dark theme and shared components (`.btn`, `.input`,
`.field`, `.card`). The original's light/dark toggle is gone because the site is
dark-only.

## Security

- The site-wide CSP and security headers apply (`script-src 'self'`).
- Every POST carries the session's CSRF token (via `site.postJson`) and is
  rejected otherwise **(changed: the original had no CSRF protection)**.
- Request values never reach a file path **(changed)**.

## Not in scope (not in the original either)

Server-side stat tracking, follow-up chat, uploads, course generation. See `plan.md`.
(Sign-in itself exists now: the shared site accounts, `decisions.md` D19.)
