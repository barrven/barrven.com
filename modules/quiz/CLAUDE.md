# quiz module (Infini Quiz)

Generates multiple-choice questions from course lesson transcripts using an
LLM API (OpenAI or Anthropic). Ported from the quiz feature of
`barrven/venabar.com-MVC`. Listed on `/projects`; not in the nav. The site-wide rules in the root `CLAUDE.md` apply
(strict types, `e()`, CSP, CSRF, `HttpException`). See `README.md`, and `docs/`
for the spec, plan and decisions.

## Layout

- `module.php`: routes `GET /quiz`, `GET /quiz/lesson`, `POST /quiz/api/question`.
- `Controller.php`: thin; renders views and returns the generator's JSON.
- `Courses.php`: reads manifests and resolves a lesson. The only place that
  turns user input into a file path.
- `RateLimiter.php`: per-visitor hourly and global daily caps on live calls (SQLite,
  `migrations/001_rate_limit.sql`). `ClientIp.php`: the visitor's IP, Cloudflare-aware.
- `QuizGenerator.php`: builds the prompt, calls the model (or the canned
  response when `QUIZ_MODE=test`), validates the reply.
- `History.php`: the questions already asked, per lesson, in the session
  (`$_SESSION['quiz_history']`), capped. The controller reads it before a call and
  adds the returned question after.
- `Llm/`: provider layer. `Client.php` (abstract: HTTP + the `generateJson()`
  contract), `OpenAi.php`, `Anthropic.php`, `Factory.php` (picks one from
  `QUIZ_MODEL_PROVIDER`).
- `views/index.php` (picker, with the sign-in note), `views/lesson.php` (quiz).
- `data/`: `courses/<name>.json` manifests, `courses/<folder>/<n>.txt`
  transcripts, `quizPrompt.txt`, `responseSchema.json`, `exampleRes.json`.
- `tests/run.php`, `docs/`.
- Assets: `public/assets/quiz/`: `quiz.css`, `picker.js` (course/lesson accordion), `quiz.js`
  (lesson page), `stats.js` (localStorage stats, no DOM), `stats-panel.js` (picker page
  stats and review list).

## Config (`.env`, git-ignored)

- `QUIZ_MODEL_PROVIDER`: `openai` (default) or `anthropic`.
- `QUIZ_MODEL`: model id for that provider. Empty uses the provider's default
  (`gpt-4o-mini` / `claude-haiku-5-5`).
- `QUIZ_API_KEY`: key for that provider. Required for real questions.
- `QUIZ_LIMIT_PER_HOUR` (per visitor, default 30) and `QUIZ_LIMIT_PER_DAY` (everyone,
  default 300): rate limits on live calls. `0` = off.
- `QUIZ_MODE=test`: serve `data/exampleRes.json` instead of calling a provider.

## Commands

- Tests: `php modules/quiz/tests/run.php` (never calls a provider; HTTP is faked) and
  `node modules/quiz/tests/stats.test.js` (the stats storage logic).
- Run: `QUIZ_MODE=test ./serve.sh`, then open `/quiz`.

## Rules specific to this module

- Who is signed in comes from `Modules\Account\Auth::user()` (the site accounts shared
  with the tier list, `docs/decisions.md` D19). Never read the session key or
  `account.sqlite` directly, and don't add quiz-only accounts.
- Never put a request value in a file path. Go through `Courses::lesson()`,
  which only accepts a course folder and sub-section title that exist in a
  manifest.
- Visitors see provider errors only as `The <provider> API request failed with status N.`
  The provider's `error.message` (key redacted) goes to `storage/logs/quiz.log`, and
  into the response only under `APP_DEBUG`. Never show or log the key or the full
  response body. First place to look when the quiz errors: `storage/logs/quiz.log`.
- Only live provider calls are rate limited, and the check happens in the controller
  before the call. Never read `HTTP_CF_CONNECTING_IP` directly; go through
  `ClientIp::resolve()`, which ignores it unless the connection is from Cloudflare.
- Stats are browser-only (`localStorage` key `quiz.stats.v1`). Go through `window.quizStats`;
  don't read or write the key from the pages. A change to the stored shape needs a new key
  version and a migration in `stats.js`. Build review/stats DOM with `textContent`.
- Model output is untrusted. It goes through `QuizGenerator::isValidQuestion()`
  before reaching the client.
- Nothing from the request goes into the prompt except the course and lesson, and
  those only after `Courses::lesson()` has matched them to a manifest. The
  do-not-repeat history comes from `History` (the session), never from the browser.
- Build DOM in JS with `textContent`, never `innerHTML` with model or manifest text.
- The API call goes through `site.postJson()` so it carries the CSRF token.
- Manifest `subSections` titles must start with the lesson number
  (`"12. What Is a CPU"`). That number is the transcript's file name.
- New behaviour gets a check in `tests/run.php`.

## Adding a provider

1. Add `Llm/<Name>.php` extending `Client`: implement `name()` and `generateJson()`,
   build the request, call `$this->post()`, return `['data' => array]` or
   `['error' => string]`. Set `DEFAULT_MODEL`.
2. Register it in `Llm/Factory.php` `PROVIDERS`.
3. Add request/response checks to `tests/run.php` using the fake transport.

## Adding a course

1. Add `data/courses/<folder>/<n>.txt` transcripts. UTF-8 is preferred, but
   Windows-1252 files work: `QuizGenerator::utf8()` converts them on read (invalid
   UTF-8 makes `json_encode` throw, which shows as "Something went wrong").
2. Add `data/courses/<name>.json`: `name`, `folder`, `description`,
   `sections[{title, description, subSections[]}]`.
3. Run the tests, then check it in the picker.
