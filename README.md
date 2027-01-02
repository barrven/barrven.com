# barrven.com

Personal PHP website that hosts a few small apps ("modules"): a homepage, a
scale randomizer, a drone/metronome, a tier list maker, a quiz generator, and a private admin portal. Conventions and
security rules for contributors live in [`CLAUDE.md`](CLAUDE.md).

## Modules

| Module | URL | Description |
| --- | --- | --- |
| Home | `/`, `/projects` | Homepage and an auto-generated project list built from each module's `module.php`, plus links to older practice projects (`public/assets/older/`). |
| Tier List Maker | `/tierlist` | Upload images or video and sort them into S/A/B/C/D tiers, or open a group vote and let everyone with the room code vote on each one's tier together, one at a time. Making lists needs a site account; joining a room (`/tierlist/join`) doesn't. SQLite-backed; an owner can also create a view-only share link (`/tierlist/shared/<token>`) that needs no account. Uploads are served only to their owner, the people in a room over them, and anyone with the list's share link. |
| Drone + Metronome | `/drone` | Drone for long tones, scales and arpeggios. Piano or circle-of-fifths note selection, metronome, keyboard shortcuts. Old `/drone-app` redirects here. |
| Scale Randomizer | `/randomizer` | Shows four scales at a time to play from memory, with suggested articulations and a matching arpeggio. Renders notation with a vendored copy of [OpenSheetMusicDisplay](https://opensheetmusicdisplay.org/). Progress and "problem" scales are kept in `localStorage`. Signed-in accounts can have an AI etude written from a Custom set (Claude via the Anthropic API; needs `ETUDE_API_KEY`). |
| Infini Quiz | `/quiz` | Pick a course and lesson and get generated multiple-choice questions with explanations. Questions come from an LLM (OpenAI or Anthropic) using the lesson transcript; needs `QUIZ_API_KEY` (or `QUIZ_MODE=test` for a canned question). Signed-out visitors see a note that signing in will let them make their own quizzes (not built yet). See `modules/quiz/README.md`. |
| Accounts | `/account/login`, `/account/register` | One account for the tier list and the quiz (`modules/account`, `storage/db/account.sqlite`). Username + password, an emailed 6-digit code to confirm the address at sign-up, email password reset, and a Cloudflare Turnstile check. Sign-up codes need SMTP (`SMTP_*`); without it production refuses sign-ups and dev writes the code to `storage/logs/account.log`. Tests: `php modules/account/tests/run.php`. |
| Resume | `/resume` | Resume page driven by JSON in `modules/resume/data/` (`experience.json`, `skills.json`), with a skills UI linking skills to jobs and duties. |
| Blog | `/blog`, `/blog/<slug>` | Markdown posts in `modules/blog/posts/<slug>.md` with front matter (`title`, `date`, `summary`, `tags`, `draft`, `updated`), rendered by a built-in safe Markdown parser, with fenced code highlighted on the server (`Core\Highlighter`; tests: `php tests/run.php`). Drafts are hidden. |
| Admin | `/admin` | Private admin portal, not linked from the nav or `/projects`. Separate from site accounts, password plus authenticator-app (TOTP) sign-in. The dashboard shows visitor stats and recent admin activity; log viewer, user management and CMS are planned. See [Admin portal](#admin-portal). |
| Visitor stats | `POST /visit`, `POST /consent`, `/privacy` | First-party page-view counting (`modules/analytics`, beacon `public/assets/core/visit.js`) with a cookie banner and privacy policy, shown on the admin dashboard. See [Visitor stats](#visitor-stats). |

## Stack

- PHP 8.2+ (8.3 in production), no framework, no Composer.
- Apache with mod_php in production; PHP's built-in server for local dev.
- SQLite, one file per module at `storage/db/<module>.sqlite`. Schema changes
  are `modules/<name>/migrations/NNN_*.sql`, applied automatically once each
  (tracked with `PRAGMA user_version`).
- Config from a git-ignored `.env`, parsed by hand in `src/config.php`.
- No inline scripts and no CDNs: the CSP is `script-src 'self'`.

## Layout

```
public/             Web root: index.php (front controller) and assets/
  assets/core/      Shared site.css (design tokens, components), site.js, theme.js
  assets/core/themes/  One CSS file per colour theme (palette tokens only)
  assets/<module>/  Per-module CSS/JS (and vendored libraries)
src/                Core: bootstrap, config, helpers, Core\* classes, templates
modules/<name>/     module.php (routes, nav), controllers, views/, migrations/, data/
storage/            Git-ignored runtime data: db/, uploads/, logs/, sessions/, backups/
deploy/             install.sh (server/dev setup) and apache-vhost.conf
dev-server.php      Router script for `php -S`
serve.sh            Cross-platform bash script to start the dev server (finds PHP 8.2+)
```

Every request goes through `public/index.php` -> `Core\App::run()`, which
starts the session, sends security headers, checks CSRF on POSTs, loads every
`modules/*/module.php` and dispatches the route. See `src/Core/Modules.php`
for the module definition format and `CLAUDE.md` for how to add one.

## Colour themes

Visitors pick a theme from the sun/moon button in the header; with no choice
the site follows the device's light/dark setting. A theme is one file,
`public/assets/core/themes/<id>.css`, that sets the palette tokens listed in
the "Theme contract" at the top of `public/assets/core/site.css`:

```css
/* Theme: Forest
   Scheme: dark
   Order: 70 */
:root[data-theme="forest"] {
    color-scheme: dark;
    --bg: #0f1a14;
    /* ...every token in the contract... */
}
```

Drop the file in and it appears in the picker; `php tests/run.php` checks it
sets every token and that its text colours pass WCAG AA contrast.

## Running locally

The app builds root-absolute URLs, so it must be served from a domain root,
not from a subfolder of XAMPP's `htdocs`. Use PHP's built-in server:

```
./serve.sh                   # any OS (Git Bash on Windows), http://localhost:8000
./serve.sh 8080              # different port
PHP=/path/to/php ./serve.sh  # override PHP auto-detection
php -S localhost:8000 -t public dev-server.php
```

1. Optionally run `bash deploy/install.sh --dev` to install PHP 8.2+ and SQLite
   (Homebrew, winget/Chocolatey/Scoop, apt, dnf or pacman) and create
   `storage/` and `.env`.
   `serve.sh` also creates `storage/db`, `storage/uploads` and `storage/logs`.
2. Optionally create a `.env` in the repo root (all keys optional):

   ```
   APP_ENV=local
   APP_DEBUG=true
   APP_URL=http://localhost:8000
   ```

   With `APP_DEBUG=true` errors are shown in the browser. Otherwise they are
   logged to `storage/logs/`.

   The quiz module also reads `QUIZ_MODEL_PROVIDER` (`openai` or `anthropic`),
   `QUIZ_MODEL`, `QUIZ_API_KEY` and `QUIZ_LIMIT_PER_HOUR` / `QUIZ_LIMIT_PER_DAY` (rate limits, default
   30 per visitor per hour and 300 per day overall) and `QUIZ_MODE=test` (serve a
   canned question without calling an LLM).
   The scale randomizer's etudes read `ETUDE_API_KEY` (an Anthropic API key; `ANTHROPIC_API_KEY` is used
   if it is unset), `ETUDE_MODEL` (default `claude-opus-5-5`), `ETUDE_LIMIT_PER_HOUR` (per account, default 5)
   and `ETUDE_LIMIT_PER_DAY` (all accounts together, default 100), and `ETUDE_MODE=test` (a canned etude,
   no API call). Without a key the button answers "Etudes are not available yet."
   Live mode spends API credits. Load the quiz's courses once with
   `php modules/quiz/bin/import-course.php modules/quiz/data/seed/*.json`.

## Admin portal

Admins are separate from site accounts: they live in `storage/db/admin.sqlite`
and use their own session keys. There is no sign-up page; every admin is created
from the command line, with two-factor authentication from the start.

```
php modules/admin/bin/create-admin.php <username> <email> [--role=owner|editor]
php modules/admin/bin/create-admin.php <username> --reset
php modules/admin/bin/create-admin.php <username> --set-role=owner|editor
```

`--set-role` promotes or demotes an existing admin (recorded in the audit log); the
password and 2FA key are unchanged, and the new role applies from their next page.

The first form creates an admin. `--reset` issues a new password and 2FA key for
an existing one, and is also the way back in if you lose your authenticator or get
locked out. Both print a random password and an authenticator key **once**: add the
key to an authenticator app (manual entry, time-based) before closing the terminal.
Then sign in at `/admin`.

- Sign-in is password, then a 6-digit code. Five wrong passwords or codes in a row
  lock the account for 15 minutes, and a code can't be used twice.
- A sign-in lasts 30 days (`Core\Security::KEEP_SECONDS`, shared with site accounts). Each request re-checks the
  account, so disabling an admin takes effect immediately.
- Every admin page starts with `Guard::require($role)`, which redirects to sign-in
  if there is no valid session. Roles: `owner`, `editor`.
- Sign-ins and admin actions are recorded in the `admin_audit` table and in
  `storage/logs/admin.log`.
- Tests: `php modules/admin/tests/run.php`.
- Feedback sent by other software arrives at `/admin/feedback` (see "Feedback API" below).

### Visitor stats

The dashboard (`/admin`, ranges today / 7 / 30 / 90 days / 12 months) shows
unique visitors, pageviews, visits, returning visitors, pages per visit, bounce
rate, time on page, visit length, people active now, the share of visits that
accepted cookies, a daily chart, top and landing pages, recent visits (with IP
address and the pages viewed, for visitors who accepted cookies), traffic
sources (search, social, AI assistants, other sites, `utm_` campaigns),
countries, devices, browsers, operating systems, languages and time of day.

How it works: `public/assets/core/visit.js` (on every page via the layout) sends
a beacon to `POST /visit` when a page opens, and again with the time the page
was visible and in use and how far it was scrolled when the visitor leaves.

- A cookie banner (every page; "Cookie settings" in the footer reopens it)
  asks for consent. **Accept**: a 13-month `barrven_vid` cookie recognises
  returning visitors, and the IP address and user agent are stored with each
  view (cleared after 13 months). **Reject or no answer**: no cookie and no IP
  stored; the visitor is a hash of IP + user agent keyed with a random salt
  that is replaced every day and then deleted, so they count once per day.
- The privacy policy is at `/privacy` (`modules/analytics/views/privacy.php`).
  Update it, and its date, whenever the site collects something new (for
  example when ads are added).
- Not counted: bots, automated browsers, error pages, `/admin`, a signed-in
  admin, and any browser excluded with the button on the dashboard.
- Countries come from Cloudflare's `CF-IPCountry` header (only believed when the
  request came through Cloudflare). Raw rows are kept for two years in
  `storage/db/analytics.sqlite`.
- Tests: `php modules/analytics/tests/run.php`.

On a new server, create your admin with the CLI right after deploying: until you
do, `/admin` is only a sign-in page with no accounts behind it.

## Deploying

`deploy/install.sh` provisions a Debian/Ubuntu, RHEL-family or Windows server (Apache,
PHP, SQLite, vhost, PHP limits, permissions, `.env`) and is safe to re-run:

```
sudo bash /var/www/barrven.com/deploy/install.sh --prod
```

On Windows, run `bash deploy/install.sh --prod` from an Administrator Git Bash
with Chocolatey installed: it installs Apache and thread-safe PHP (mod_php) to
`C:/Apache24` and `C:/php`, registers the `Apache2.4` service and opens the
Windows Firewall. Override with `APACHE_ROOT` / `PHP_DIR`.

The mode is always explicit: `--prod` (Apache server, needs root/Administrator) or `--dev`
(PHP + SQLite and `storage/` only, for macOS/Windows/local). With neither flag
it asks; without a terminal it refuses. `MODE=server|dev` also works.

If run from a terminal it also prompts for a Cloudflare origin certificate and
key (checks they match) and enables HTTPS on :443; without them it serves HTTP
only, for Cloudflare "Flexible" SSL. `deploy/apache-vhost.conf` is a copy of
the live vhost; keep it in sync. On the live server the working tree is the
site, so edits go live immediately.

After each deploy, load the quiz's built-in courses (safe to re-run; it writes nothing
when they haven't changed). Run it as the web user so a new database belongs to Apache:

```
cd /var/www/barrven.com && sudo -u www-data php modules/quiz/bin/import-course.php modules/quiz/data/seed/*.json
```

Tier list files uploaded before thumbnails existed get theirs the first time they are shown. To make them all at once (safe to re-run):

```
cd /var/www/barrven.com && sudo -u www-data php modules/tierlist/bin/make-thumbnails.php
```

## Backups

User data lives in `storage/` (`db/*.sqlite` and `uploads/`), not in git. Backups
are **pulled**: a machine you control (e.g. your home computer) connects to the
server and stores the result in an encrypted restic repository (e.g. Cloudflare
R2). The server holds no credentials for the repository, so an attacker on the
server cannot delete or overwrite backups.

```
droplet  <--SSH, read-only key--  home machine  --S3 API, R2 token-->  R2 bucket
```

- `deploy/backup-user.sh` (server, root): creates the `bvbackup` user. It has no
  password and reads `storage/` through the web user's group. Its SSH key has
  `restrict`, an optional `from=` IP and a forced command,
  `deploy/backup-serve.sh`, which ignores whatever is asked and streams one tar
  of consistent database snapshots (`sqlite3 .backup`, never a raw copy of a live
  file) plus `storage/uploads` and `storage/logs`. `--include-env` adds `.env` (API and SMTP
  secrets); without it, keep `.env` in a password manager.
- `deploy/backup-pull.sh` (home machine): pulls, checks that every database
  passes `PRAGMA integrity_check` and that nothing is a link or special file,
  then `restic backup`, `forget --prune` (7 daily, 4 weekly, 6 monthly) and a
  monthly `restic check`. It pings `HEALTHCHECK_URL` only on success. Settings
  are in `~/.config/barrven-backup.env`; the header of the script lists them.

Set up once:

```
# home machine
ssh-keygen -t ed25519 -f ~/.ssh/barrven_backup -N ''
ssh-keyscan <droplet-ip> >> ~/.ssh/known_hosts      # then compare the fingerprint
# server
sudo bash deploy/backup-user.sh --key /path/to/barrven_backup.pub --from <home-ip>
# home machine: create the R2 bucket and a bucket-scoped API token, write the
# env file (chmod 600), then
bash deploy/backup-pull.sh --init && bash deploy/backup-pull.sh
```

Schedule it from cron/launchd/systemd on the home machine. If the machine is
off or a run fails, no health-check ping arrives and you get alerted.

The R2 token needs delete rights for `forget --prune`, so if the home machine is
compromised the repository can be too: also enable a retention (bucket lock)
rule on the bucket, and keep the restic password in a password manager.

**Rebuild from nothing:** new droplet, clone, `sudo bash deploy/install.sh --prod`,
recreate `.env` (from the backup if `--include-env` was used, else your password
manager), then from the home machine:

```
restic restore latest --tag barrven --target /tmp/restore
rsync -a /tmp/restore/db/ root@<droplet>:/var/www/barrven.com/storage/db/
rsync -a /tmp/restore/uploads/ root@<droplet>:/var/www/barrven.com/storage/uploads/
# server:
sudo chown -R www-data:www-data /var/www/barrven.com/storage
sudo chmod -R u=rwX,g=rX,o= /var/www/barrven.com/storage
sudo chmod -R go= /var/www/barrven.com/storage/sessions
```

Then run the quiz course import above. Test a restore into a scratch directory
before relying on the backups. Restoring replaces whatever databases exist.

## Notes

- Timezone is `America/New_York` (`APP_TIMEZONE` in `src/config.php`).
- Tier list uploads: images and video are accepted, type-sniffed by content,
  stored under `storage/uploads/tierlist/<user_id>/` with random names. Upload
  size limits come from PHP (`install.sh` sets 64M a file, 96M a request, 50 files a
  request). The browser sends a big pick in several requests (`tierlist/upload.js`, at
  most 40 files / 60 MB each), so 200+ files at once is fine and Cloudflare's 100 MB
  request limit is never hit. Thumbnails (`Modules\Tierlist\Thumbnail`, in
  `uploads/tierlist/<user_id>/thumbs/`) need `php-gd` for images and `ffmpeg` for
  videos; without them the page falls back to the full files.
- The randomizer's 426 MusicXML files are in `modules/randomizer/data/mxml/`,
  named like `B-flat-minor-harmonic-2-slurred-2-tongued.musicxml`, and are
  served by `/randomizer/mxml/<file>` (name restricted by the route and
  checked with `realpath`).
- Remote: `git@github.com:barrven/barrven.com.git` (`master`).

### Feedback API

`POST /api/feedback` takes feedback from other software (native or web): product, version and message are
required; screenshots, logs, open modules and device details are optional. Each app needs its own key
(create one at `/admin/feedback/keys`; it is shown once). Rate limited per IP, per key and overall
(`FEEDBACK_LIMIT_PER_HOUR`, `FEEDBACK_LIMIT_PER_DAY`, `FEEDBACK_LIMIT_PER_KEY_HOUR`); screenshots and logs
are deleted after 90 days. Owner reviews it at `/admin/feedback`, and gets one
email (to `MAIL_TO`) when 5 are unread. Fields, limits and a curl example: `modules/feedback/docs/api.md`.
Tests: `php modules/feedback/tests/run.php`.
