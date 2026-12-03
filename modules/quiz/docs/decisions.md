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

The original built a file path straight from `?course=` and `?detail=`, so
`course=../../..` could read arbitrary `.txt` files into the prompt.
`Courses::lesson()` now requires the course folder and the exact sub-section
title to exist in a manifest, and derives the section from the manifest. A client
can no longer choose a path or inject its own `<section>` text into the prompt.
Tests cover the traversal cases.

## D5. Routes under `/quiz`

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
