# barrven.com

Personal PHP website hosting small apps ("modules"): a homepage, a scale
randomizer, a drone/metronome, a tier list maker, a quiz generator, a
data-driven resume page, a Markdown-backed blog, and a private admin portal,
with switchable colour themes and site accounts shared by the tier list and quiz. See `README.md` for setup and deployment.

## Stack

- PHP 8.2+ (8.3 in production), no framework, no Composer. Apache (mod_php) on
  Ubuntu; PHP's built-in server locally.
- SQLite, one database file per module (`storage/db/<module>.sqlite`).
- Config from a git-ignored `.env` (`APP_ENV`, `APP_DEBUG`, `APP_URL`, plus the
  quiz module's `QUIZ_MODEL_PROVIDER`, `QUIZ_MODEL`, `QUIZ_API_KEY`, `QUIZ_LIMIT_PER_HOUR`, `QUIZ_LIMIT_PER_DAY`, `QUIZ_MODE`), parsed by hand in
  `src/config.php` into constants and the environment.
- The server's working tree is the live site: edits to `/var/www/barrven.com`
  (a git checkout) go live immediately.
  Deploy by pulling there.

## Layout

- `public/`: web root. Only `index.php` (the front controller) and `assets/`.
  - `assets/core/`: shared `site.css` (design tokens + components),
    `site.js` (nav toggle, `site.fetch`/`site.postJson` with CSRF, dialogs)
    and `theme.js` (theme picker), plus `themes/<id>.css` (one per theme).
  - `assets/<module>/`: that module's CSS/JS (and vendored libraries).
- `src/`: the core.
  - `bootstrap.php`: constants, autoloader, timezone, error handler.
  - `Core/App.php`: per request, starts the session, sends security headers,
    checks CSRF on POST, loads modules, dispatches.
  - `Core/Router.php`, `Request.php`, `Response.php` (html/json/redirect/file
    with Range support), `View.php` (templates + shared layout),
    `Modules.php` (discovers `modules/*/module.php`), `Security.php` (session,
    headers/CSP, CSRF), `Db.php` (per-module SQLite + migrations),
    `Upload.php` (content-sniffed uploads), `Markdown.php` +
    `Highlighter.php` (Markdown and code highlighting), `ClientIp.php` (real
    visitor IP behind Cloudflare), `Consent.php` (the cookie banner's answer and
    the visitor id cookie), `Mailer.php` (the one place
    email is sent: plain-text SMTP, e.g. Amazon SES, configured by `SMTP_HOST`,
    `SMTP_PORT`, `SMTP_USERNAME`, `SMTP_PASSWORD`, `MAIL_FROM`; the contact
    form also reads `MAIL_TO`), `ErrorHandler.php`, `Log.php`,
    `HttpException.php`, `Theme.php` (discovers themes, reads the
    `barrven_theme` cookie), `Seo.php` (search and link-preview tags, below).
  - `templates/layout.php` (the one page shell, with the footer),
    `templates/theme-picker.php` (the header's theme menu),
    `templates/account-badge.php` (header badge for any signed-in account;
    accent-filled with an "Admin" tag for an admin, neutral for a site account;
    an admin who is also signed in to a site account shows as the admin),
    `templates/consent-banner.php` (cookie banner, every page except /admin),
    `templates/error.php`.
  - `helpers.php`: `e()`, `url()`, `asset()`, `csrf_token()`, `csrf_field()`.
- `modules/<name>/`: one folder per module (`home`, `projects`, `tierlist`, `drone`,
  `randomizer`, `quiz`, `resume`, `blog`, `account`, `admin`, `analytics`, `theme`). `modules/quiz` has its own
  `CLAUDE.md`, `docs/`, `tests/run.php` and `bin/import-course.php` (loads courses from
  `data/seed/`; run after every deploy); `modules/admin` has `tests/run.php`
  and `bin/create-admin.php`; `modules/account` has `tests/run.php`.
  - `module.php` returns its definition: title, description, nav, url,
    project flag, order, routes, redirects (format documented in
    `src/Core/Modules.php`).
  - `data/` holds module data (e.g. randomizer's 426 MusicXML files).
  - Controller classes (namespace `Modules\<Name>\`, autoloaded from this
    folder), `views/`, `migrations/NNN_*.sql`, `data/`, `docs/`.
- Site accounts (`modules/account`, `/account/login`, `/register`, `/verify`,
  `/forgot`, `/reset`, `POST /logout`): one account for the tier list and the
  quiz, in `account.sqlite`. Other modules only call `Modules\Account\Auth`:
  `Auth::user()` (`{id, username}` or null) and `Auth::loginUrl($next)` /
  `registerUrl($next)`; every account page goes back to `?next=` afterwards,
  checked by `Auth::safeNext()` so it can't point off-site. A session is honoured
  only while the account exists, its password hasn't been reset since sign-in
  (`users.session_version`), and it is inside the idle (7 days) and absolute
  (30 days) limits (`Auth::valid()`). Sign-up is two steps:
  the details are kept in `signups` and a 6-digit code is emailed (only its
  SHA-256 is stored); the account is created only when the code is entered in
  the same browser. A code lasts 15 minutes and allows 5 wrong tries; a sign-up
  gets 3 codes, at most one a minute (`AuthController::CODE_*`). Without SMTP,
  production refuses sign-ups and other environments write the code to
  `storage/logs/account.log`. Every existing username is taken, including old
  password-less ones: they are never claimable. Accounts used to live in
  `tierlist.sqlite`: the first time `account.sqlite` is opened,
  `Store::importLegacyUsers()` copies them (password-less ones inert) with the
  same `user_id` (the tier list's lists and uploads are keyed by it), so a new
  account can never get an old id. The tier list keeps a row per account in its own
  `users` table only for the `lists.user_id` foreign key
  (`Tierlist\Store::createList`); its old `email`, `password_hash`, `session_version`
  and `password_resets` are no longer read, and a later tier list migration should
  clear them once the import has run on the server. Reset-link URLs come from
  `Request::baseUrl()`, never the Host header. Tests: `php modules/account/tests/run.php`.
- Admin (`modules/admin`, `/admin`): separate from site accounts (own
  `admin.sqlite`, own session keys). No public registration: create or reset an
  admin with `php modules/admin/bin/create-admin.php <username> <email>` (or
  `<username> --reset`), which prints a random password and TOTP key once. Sign-in
  is password then 6-digit authenticator code, with lockout and replay protection.
  Every admin action starts with `Guard::require($role)` (fails closed) and
  writes `Audit::record()`. "Remember this device" at sign-in (`Admin\Devices`,
  `admin_devices`) keeps a browser signed in for 90 days, fixed, via an HttpOnly
  cookie whose SHA-256 is stored; `Guard::current()` restores a session from it (no
  password or code), and sign-out, "Forget" (`/admin/devices`) and
  `Store::resetCredentials()` delete it. `/admin/users` (owner only) lists site
  accounts with unlock and sign-out-everywhere, via `Modules\Account\Store`.
  Tests: `php modules/admin/tests/run.php`.
- Visitor stats (`modules/analytics`): `public/assets/core/visit.js` (loaded by
  the layout on every page) beacons `POST /visit` on page open and on leave
  (engaged time, scroll depth); `Collector` filters bots, admin paths and
  signed-in admins, `Store` writes `analytics.sqlite`, `Report` reads it for the
  dashboard (`modules/admin/views/stats.php`, charts in `Modules\Admin\StatsView`,
  tooltips in `public/assets/admin/admin.js`). The same module serves
  `POST /consent` (banner Accept/Reject; works without JS) and `GET /privacy`
  (`views/privacy.php`, the privacy policy).
  Consent rules (`Core\Consent`, cookies set by the server, 13 months, never
  extended): only after "Accept" may a view carry the `barrven_vid` visitor id,
  the IP address and the user agent (`views.consent = 1`; IP and user agent are
  cleared after `Store::IP_RETAIN_DAYS`). Without consent a visitor is only an
  HMAC of IP + user agent with a daily random salt that is deleted the next day
  (`Store::salt`), and nothing personal is stored. Accepting adopts that day's
  anonymous views (`Store::adopt`). Never store a full referrer URL. If the
  site starts collecting anything new (ads, forms, third parties), update the
  privacy policy and its date. Quiz thumbs up/down are kept here too
  (`quiz_ratings`, one row per visitor and question, same visitor key via
  `Store::visitorFor()`), posted by the quiz's `.../rating` endpoint after it checks
  the question was served, and shown on the dashboard as "Quiz ratings".
  Tests: `php modules/analytics/tests/run.php`.
- Feedback API (`modules/feedback`): `POST /api/feedback` collects feedback from other
  software, native or web (product, version, message plus optional platform, open modules,
  `custom`, screenshots and logs); `GET /api/feedback/schema` describes it. Each app has its own key
  (`X-Feedback-Key`, `Feedback\Keys`: created and revoked at `/admin/feedback/keys`, shown once,
  only the SHA-256 stored, bound to one product). The path is in `Core\Security::CSRF_EXEMPT` (the
  only CSRF exemption) and also relies on size caps, content-sniffed attachments
  (`storage/uploads/feedback`) and `Feedback\RateLimiter` (per IP, global and per key:
  `FEEDBACK_LIMIT_PER_HOUR` / `_PER_DAY` / `_PER_KEY_HOUR`). `Feedback\Retention` deletes
  attachments after 90 days, at most once a day, from the next submission. `Submission` validates, `Store` keeps `feedback.sqlite`.
  Reviewed at `/admin/feedback` (owner only, `Admin\FeedbackController`); opening one marks it read.
  When 5 are unread one reminder email goes to `MAIL_TO` (`Store::reminderDue()`, re-armed when the
  count drops below 5). Details in `modules/feedback/docs/api.md`. Tests: `php modules/feedback/tests/run.php`.
- SEO (`Core\Seo`, `modules/seo`): `View::page()` options `description`, `titleFull`,
  `canonical`, `robots`, `image`, `type`/`article` and `jsonld` become the page's meta
  description, canonical link, Open Graph/Twitter tags and JSON-LD (the one allowed inline
  `<script>`: a `type="application/ld+json"` data block is not executed, so the CSP
  doesn't apply; `Seo` escapes `<` and `&` in it). Every indexable page needs a unique
  `title` and `description`. Private or utility pages are `noindex` and get no other tags:
  modules in `Seo::NOINDEX_MODULES` (account, admin, tierlist, core's error page) by
  default, others with `'robots' => 'noindex, follow'` (blog tags, quiz lessons, a visitor's
  own quiz course, `/quiz/new`). Don't disallow those in robots.txt: a crawler that can't
  fetch a page never sees its `noindex`. `/robots.txt` and `/sitemap.xml` are served by
  `modules/seo`; the sitemap is the sum of each module's `'sitemap'` callable (format in
  `src/Core/Modules.php`), so a new public module adds its pages there and a module with no
  entry stays out. The default link-preview image is the 512px site icon; a 1200x630 image
  at `Seo::DEFAULT_IMAGE` would be better. Tests: `php tests/run.php`.
- Resume: content lives in `modules/resume/data/*.json`, read by
  `Modules\Resume\Content` (skills link to jobs/duties by id).
- Older practice projects are static pages in `public/assets/older/`, linked
  from `/projects`.
- Blog: posts are `modules/blog/posts/<slug>.md` with front matter (`title`,
  `date`, `summary`, `tags`, `draft`, `updated`), rendered by `Core\Markdown`
  (safe: raw HTML is escaped) and parsed by `Core\FrontMatter`. Only
  `Modules\Blog\PostStore` reads posts, so a CMS can swap the storage later.
- Colour themes: every `public/assets/core/themes/<id>.css` is a theme. It
  sets the palette tokens of the "Theme contract" (top of `core/site.css`)
  under `:root[data-theme="<id>"]` and starts with a `Theme:` / `Scheme:` /
  `Order:` header comment that `Core\Theme` reads; nothing else registers it.
  `site.css` derives the rest (hover, header, overlay, glows, shadows, viz) with
  `color-mix()`; a theme may override those too, and may add a few rules
  scoped to its selector. The layout puts `data-theme`, `data-scheme`
  (light|dark) and `data-theme-choice` on `<html>` from the `barrven_theme`
  cookie (set by `POST /theme`, `modules/theme`) and loads only the needed
  theme stylesheets. No cookie means "system": `core/theme.js` runs in `<head>`
  (not deferred) and swaps `Theme::SYSTEM_DARK` for `SYSTEM_LIGHT` before first
  paint when the device prefers light. The picker is a `<details>` form, so it
  works without JS. `php tests/run.php` checks every theme sets the contract
  and passes WCAG AA. Fixed colours that must not follow the theme: `--ink`
  (text on silver, medals and tier colours), `--silver-gradient`, the tier
  list's media viewer and lightbox, the QR code, sheet music paper and the
  drone's piano keys. Scripts can listen for `barrven:theme` on `document`.
- Code highlighting: `Core\Markdown` passes fenced blocks that name a language
  to `Core\Highlighter` (server-side, no JS). It emits semantic classes
  (`tok-keyword`, `tok-function`, `tok-type`, `tok-property`, ... plus `tok-def`
  on definitions), never colours; the palette is each theme's `--syn-*`
  tokens and the `.tok-*` rules in `core/site.css`. A language is a list of `[role, regex]`
  rules plus a classify pass that reads neighbouring tokens. Unknown languages
  fall back to escaped plain text. Core tests: `php tests/run.php`.
- `storage/`: git-ignored, not web-accessible. `db/`, `uploads/<module>/`,
  `logs/` (`app.log`, `php-error.log`, per-module logs), `backups/`.
- `deploy/apache-vhost.conf`: copy of the live vhost
  (`/etc/apache2/sites-available/barrven.conf`, generated by `install.sh`;
  DocumentRoot `/var/www/barrven.com/public`, Cloudflare origin cert on :443).
  Apache rewrites every request that isn't a real file under `public/` to
  `/index.php`. Keep the copy in sync if the vhost changes.
- Backups are pulled, never pushed: the server must hold no credentials for the
  backup store. `deploy/backup-user.sh` (server) creates the read-only `bvbackup`
  user whose SSH key is forced to `deploy/backup-serve.sh` (a tar of `sqlite3
  .backup` snapshots plus `storage/uploads` and `storage/logs`); `deploy/backup-pull.sh` runs on the
  owner's home machine and stores to restic (Cloudflare R2). Never raw-copy a live
  `.sqlite`. A new module that keeps data under `storage/` must be added to
  `backup-serve.sh` if it isn't `db/*.sqlite`, `uploads/` or `logs/`. See README "Backups".
- `deploy/install.sh`: idempotent, cross-platform setup. Server mode (root on
  Debian/Ubuntu, RHEL family, or elevated Windows via Chocolatey): Apache, PHP, SQLite, vhost, PHP limits,
  permissions, `.env`; from a terminal it prompts for a Cloudflare origin
  cert/key and enables HTTPS on :443. Dev mode (macOS, Windows, other, or no
  root): installs PHP + SQLite via the platform package manager, creates
  `storage/` and `.env`. The mode is explicit: `--prod` or `--dev` (or
  `MODE=server|dev`); with neither it asks, and refuses without a terminal.
- `dev-server.php` + `serve.sh`: local dev with `./serve.sh [port]` (bash, any
  OS; finds PHP 8.2+ on PATH or common install dirs, `PHP=/path` overrides),
  which creates `storage/{db,uploads,logs}` and runs `php -S localhost:8000
  -t public dev-server.php`. The app uses root-absolute URLs, so it can't be
  served from a subfolder of XAMPP's `htdocs`.

## Adding a module

1. Create `modules/<name>/module.php` with routes. It shows up in the nav and
   on /projects automatically (`nav`, `project`).
2. Render pages with `View::page('<name>', '<view>', $vars, ['title' => ...,
   'styles' => ['<name>/x.css'], 'scripts' => ['<name>/x.js'], 'layout' =>
   'default'|'wide'|'app'])` so they get the shared header and styles.
3. Give every public page a `description` (and a unique `title`) in the `View::page()` options,
   add its URLs to the module's `'sitemap'`, and mark private pages `'robots' => 'noindex, nofollow'`.
4. Put CSS/JS in `public/assets/<name>/`. Build on the tokens (`var(--surface)`,
   `var(--accent)`, ...) and components (`.btn`, `.card`, `.dialog`, `.field`,
   `.alert`) in `core/site.css`. Never hard-code a colour: every page must work
   in light and dark themes. Derive module colours from tokens (e.g.
   `color-mix(in srgb, var(--accent) 20%, transparent)`, `var(--hover)`,
   `var(--overlay)`), use `var(--on-accent)` for text on accent fills, and check
   the page in at least Dark and Light from the header's theme menu.
5. Data: `Db::module('<name>')` plus `migrations/001_*.sql`. Uploads:
   `Upload::store()` into `STORAGE_ROOT . '/uploads/<name>/...'`, served
   through a route that checks ownership via `Response::file()`.

## Conventions and security rules

- `declare(strict_types=1);` at the top of every PHP file, views included.
- Config-as-constants (`src/config.php`), not a config object.
- No inline `<script>` or `on*=""` attributes: the CSP is `script-src 'self'`.
  Pass data to JS with `data-*` attributes; wire events in the module's JS.
- No third-party script CDNs; vendor libraries into `public/assets/<module>/vendor/`.
- Cloudflare Turnstile (the one allowed third-party script): render widgets only
  with `site.turnstile.render(box, options)` (it sets the widget's light/dark
  `theme` from the site theme unless `options` names one) and
  `site.turnstile.reset(box)` from
  `core/site.js`, never by injecting `api.js` or setting its onload callback
  yourself. The contact dialog is on every page, so a second loader would load
  the script twice and steal the other widget's callback. A token is single-use:
  run cheap checks before `Turnstile::verify()`, and for JSON forms throw them
  with `['captcha' => 'unused']` so the client keeps its token.
- Embed YouTube from `www.youtube-nocookie.com` (the only YouTube host the CSP
  allows), so no third-party cookies are set before a visitor presses play.
- Escape all output with `e()`. Use prepared statements only.
- Every POST needs the CSRF token: `csrf_field()` in forms, `site.fetch()` /
  `site.postJson()` for fetch calls. Logout and other state changes are POST.
- Handlers throw `HttpException($status, $safeMessage)` for expected errors.
  Anything else is logged and shown as a generic error, with details only when
  `APP_DEBUG` is on.
- Scope data access to the current user (see `Modules\Tierlist\Store::ownedList`).
- Site accounts are username + password (bcrypt via `password_hash`) with an emailed code to confirm the address at sign-up and email reset links (`Modules\Account\AuthController`); sign-up, login and forgot-password are gated by Cloudflare Turnstile (`Core\Turnstile`). Codes and reset tokens are stored only as SHA-256 hashes. A module that needs a sign-in uses `Modules\Account\Auth`, never its own accounts or session keys.
- Admin portal rules: admins never share site accounts or sessions. Every
  admin controller action calls `Guard::require('owner'|'editor')` first (it
  redirects and exits when not signed in) and state changes call
  `Audit::record()`. Render admin pages through `AuthController::page()` so they
  get `Cache-Control: no-store` and `noindex`. Admin accounts are created only
  by the CLI, never by a web form. New admin sections (logs, users, CMS) belong
  in `modules/admin` and need a route, a `Guard` call and a test.
- SQLite gotcha: bind integers with `bindValue(..., PDO::PARAM_INT)` when
  comparing a number in SQL (e.g. `failed_logins + 1 >= :max`). `execute([...])`
  sends strings, and SQLite sorts every integer below every text value, so the
  comparison silently never matches.
