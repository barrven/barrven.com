# Infini Quiz

Pick a course and lesson, and get an endless stream of multiple-choice
questions generated from that lesson's text. Each answer comes with an
explanation. Questions already asked in the session are sent back to the model
so it doesn't repeat them. Every course and lesson has its own URL:
`/quiz/<course>` and `/quiz/<course>/<lesson>`.

A module of barrven.com at `/quiz`, listed on `/projects`. Ported from the quiz
feature of [`barrven/venabar.com-MVC`](https://github.com/barrven/venabar.com-MVC).

## Run it

From the site root (`./serve.sh`, see the root README). Add to `.env`:

```
QUIZ_MODE=test          # canned question, no API key needed
```

Load the built-in courses into `storage/db/quiz.sqlite` (once, and again whenever a seed
file changes):

```bash
php modules/quiz/bin/import-course.php modules/quiz/data/seed/*.json
```

Open <http://localhost:8000/quiz>. In test mode every question is the same
one (`data/exampleRes.json`), enough to exercise the whole UI.

For real questions:

```
QUIZ_MODEL_PROVIDER=openai       # or anthropic (default: openai)
QUIZ_MODEL=gpt-4o-mini           # empty = the provider's default model
QUIZ_API_KEY=...                 # key for that provider
```

and remove `QUIZ_MODE`. Live mode spends API credits on every question, so it is
rate limited: `QUIZ_LIMIT_PER_HOUR` per visitor (default 30) and
`QUIZ_LIMIT_PER_DAY` overall (default 300). `0` turns a limit off.

## Courses

Built-in courses are JSON files in `data/seed/`, one per course (format in
[`docs/decisions.md`](docs/decisions.md) D14), checked into git. The import is safe to
run again: it matches a course by slug, replaces its sections and lessons in one
transaction, and writes nothing when the file hasn't changed. It prints every problem in
a file it rejects.

On the server, run it after every deploy, as the web user so a new database belongs to it:

```bash
cd /var/www/barrven.com && sudo -u www-data php modules/quiz/bin/import-course.php modules/quiz/data/seed/*.json
```

Until it has run, `/quiz` shows "No courses yet". Slugs are permanent: they are in
links and in visitors' saved stats, so change titles, not slugs.

## Test

```bash
php modules/quiz/tests/run.php          # PHP side
node modules/quiz/tests/stats.test.js    # stats storage (needs Node)
```

Dependency-free. Covers the seed file, the import (idempotent, rejects malformed files),
slug lookups, draft and private courses, routes and pages, prompt building, response
validation, providers, the rate limiter, client IP detection and the module definition.
It never calls the API and never touches `storage/` (courses go into in-memory databases).

## Docs

- [`docs/spec.md`](docs/spec.md): what it does
- [`docs/plan.md`](docs/plan.md): roadmap
- [`docs/decisions.md`](docs/decisions.md): why it is built this way
- [`CLAUDE.md`](CLAUDE.md): working notes for Claude Code
