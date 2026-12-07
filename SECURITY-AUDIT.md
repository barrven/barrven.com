# Security audit

First pass: 5 December 2026. Rechecked 7 December 2026 against the working tree through `80eebed` ("Harden client IP, reset-link base URL and tier list sessions") and the quiz, theme, and visitor-stats work merged with it. The public site was checked again for the two issues that show up without signing in.

This is a code review plus checks against the local database, git history, and the public site. It is not a penetration test of logged-in production accounts, and the production database was not queried. `.env` was not read again on the recheck.

## Changes since 5 December 2026

Commit `80eebed` (6 December 2026) fixes the high and medium findings in this repo. That commit is not what the live site is running. `https://barrven.com/tierlist/register` still says "If you used Tier List Maker before passwords existed, enter your old username to claim it." Deploying current `master` is what closes those two on production.

| Finding | This repo | Live site on 7 December 2026 |
| --- | --- | --- |
| Username with no password can be claimed | Fixed in `80eebed` | Still the old registration page |
| Password reset leaves other sessions signed in | Fixed in `80eebed` | Same commit, so not deployed |
| Audit log trusts `CF-Connecting-IP` from anyone | Fixed. Admin and tier-list logs use `Core\ClientIp` | Same commit, so not deployed |
| Reset and feed links built from the `Host` header | Fixed. `Request::baseUrl()` refuses to run in production when `APP_URL` is empty | Same commit, so not deployed |
| Open redirect via `Location: /\host` | Still in `Response::redirect()` | Still `301` to `/\evil.example` |
| Quiz prompt included text the browser sent | Fixed. History is stored in the session. The question endpoint ignores a request body | Not rechecked on the live site |

New code since the first pass (visitor stats, cookie consent, colour themes, quiz courses in SQLite) was reviewed. Nothing in it rises to the old high or medium findings. Notes are under "New code".

## High: fixed here, still open on the live site

Registration used to treat `password_hash IS NULL` as a legacy account and let the next person who registered that username set the email and password, then sign them in. There was no ownership check, and `claimUser()` ignored whether the `UPDATE` matched, so a race could hand both callers a session.

`modules/tierlist/AuthController.php` now rejects every existing username, including password-less ones. `claimUser()` is gone. `modules/tierlist/tests/run.php` asserts the method does not exist.

The local database still has the same three password-less rows (`test` with 1 list and 8 files, `synctest1` with none, `hosttest` with 1 list and 4 files). The `session_version` column is present. On this code they cannot be claimed and cannot sign in. They still own whatever files are on disk. On production, until `80eebed` is deployed, any null-password row can still be taken over, lists and uploads included.

After deploy, delete any password-less rows (and their uploads) with:

```text
php modules/tierlist/bin/delete-legacy-users.php
```

The script only deletes rows whose `password_hash` is NULL. The claim branch does not need to come back.

## Medium: fixed here, still open on the live site

`setPassword()` now increments `session_version` and deletes reset tokens. `Modules\Tierlist\Session` reloads the user on each request and drops the session when the version differs, the account is gone, the browser has been idle for 7 days, or 30 days have passed since sign-in. A reset therefore signs out every browser, including someone who registered with an email they do not own and stayed signed in while the real owner reset the password.

Admin login already re-read the account every request. That is unchanged.

This ships in the same commit as the claim fix, so production keeps the old behaviour until that commit is deployed.

## Low

**Open redirect, still confirmed on the live site.** `GET https://barrven.com/%5Cevil.example/` returns `301` with `Location: /\evil.example`. Browsers treat that backslash as a slash, so the URL resolves to `https://evil.example/`. `Response::redirect()` blocks `//` and allows `/\`. The trailing-slash redirect in `Router::dispatch()` builds that value from the request path. Impact is phishing. The query string is not copied, so a reset token is not forwarded.

The same helper is now used in two more places:

- `POST /theme` and `POST /consent` redirect to the `return` field. The forms set it from the current path, which is escaped in the HTML. A path of `/\evil.example` (the 404 page, which still renders the banner and the theme picker) sends the browser off-site when the visitor accepts cookies or picks a theme. CSRF still applies, so another site cannot submit the form.
- Admin visitor stats link each recorded path with `<a href="<?= e($page['path']) ?>">`. `Collector::path()` accepts `/\...`. Anyone who can `POST /visit` (any visitor, with the CSRF token from a normal page load) can put that path in the dashboard. Clicking it leaves the site.

Reject `\` and `\0` in `Response::redirect()` after decoding, and reject them in `Collector::path()` as well.

**Showdown room codes.** Unchanged. Codes are 6 characters from a 32-character alphabet (about 1 billion values), and `POST /tierlist/join` has no rate limit. A code is enough to see that list's S-tier media while the room is open. Add a per-IP limit, or make the code longer, if those images are private.

**Account enumeration.** Unchanged. Registration says when a username or email is taken. Tier-list login uses a different message for a locked account than for a bad password. Admin login uses one message for all of those. Forgot-password always shows the same page, and it waits on SMTP only when the address exists, so timing still distinguishes them.

**A few smaller gaps, unchanged.**

- `Markdown::safeUrl()` allows protocol-relative `//` links. Posts are files you write today. Worth closing before a CMS edits them.
- `deploy/install.sh` serves the app on port 80 and on 443. Cloudflare already redirects `http://barrven.com` to HTTPS. The origin vhost should redirect too, and only Cloudflare ranges should be able to reach Apache.
- `HSTS` is `max-age=31536000` with no `includeSubDomains`.
- HTML under `public/assets/older/` is a real file, so Apache serves it without the PHP content security policy. No cross-user XSS was found there. A script on that origin could still call tier-list APIs with the session cookie. The CSRF token is in the HTML of any PHP page.
- The `users.username` unique index is case-sensitive, and login looks up with `COLLATE NOCASE`. No colliding rows existed on 5 December, and that schema is unchanged.

## New code

Reviewed `modules/analytics`, `modules/theme`, `src/Core/Consent.php`, `src/Core/Theme.php`, and the quiz course store.

- `POST /visit`, `POST /consent`, and `POST /theme` go through the global CSRF check. Consent and theme cookies are `Secure`, `SameSite=Lax`, and (for the visitor id) `HttpOnly`. The consent choice cookie is readable by script on purpose.
- Page views skip bots and a signed-in admin. `/admin` is not counted and does not show the banner. The IP address and user agent are stored only after Accept. The dashboard calls `Guard::require()` and escapes titles, paths, IPs, and referrer hosts. Referrers keep the host only.
- There is no rate limit on `/visit`. A visitor can insert as many views as they like. That pollutes the dashboard. It does not cross into another account.
- Quiz courses and lessons are read by slug from SQLite, not from a file path. Seed import is `modules/quiz/bin/import-course.php`, which exits unless it is the CLI. Course and lesson pages escape titles and descriptions. Draft or private courses answer 404.
- Question text sent to the model is the transcript plus questions this session was already served. A caller cannot put their own string in the prompt. Ratings are stored only for a question this session was served.
- Theme ids come from filenames matching `[a-z0-9-]+`, and swatch colours are hex colours from those files, escaped on output.

## Secrets in this workspace

Unchanged from 5 December, and `.env` was not opened again on this pass.

`.env` is gitignored and had never been committed. `https://barrven.com/.env`, the SQLite files, and `create-admin.php` returned 404. The dev server returned 404 for `/.env`.

The file on disk had live credentials: an Anthropic API key and an AWS SES SMTP user (`AKIA…`) plus its secret. A commented `TURNSTILE_SECRET_KEY` was also a real-looking secret. That audit read the file, so those values are in the session transcript. Rotate the API key, the SES credentials, and that Turnstile secret if this transcript is stored or shared, and delete the commented line. Confirm the IAM user can only send mail.

`APP_ENV=production`, `APP_DEBUG=false`, and `APP_URL=https://barrven.com` were set. Keep `APP_URL` set. Production now also refuses to build a reset link if it is empty, once `80eebed` is deployed.

Turnstile in this `.env` was Cloudflare's always-pass test pair. The live login page loaded a real sitekey, so production is checking a real widget. Do not deploy this `.env`.

This tree lives under `C:\xampp\htdocs`. Apache on port 80 was not running on 5 December. If XAMPP is started with `htdocs` as the document root, `.env`, `storage/db/*.sqlite` (password hashes and the admin TOTP secret), and uploads are downloadable. Keep using `./serve.sh`, whose document root is `public/`.

## What is already solid

Checked on the first pass, and still true where the recheck touched them: auth, CSRF, SQL, uploads, path handling, markdown, mail, and headers.

- Every unsafe HTTP method needs a CSRF token and a same-host `Origin`. The session cookie on the live site is `Secure`, `HttpOnly`, and `SameSite=Lax`. Login calls `session_regenerate_id(true)`.
- Admin sign-in is password plus TOTP, with replay protection, a 5-attempt lockout, bcrypt, and a dummy hash so missing usernames take the same time. `create-admin.php` exits unless it is the CLI. Roles fail closed.
- Tier-list queries are prepared statements, and list and file access is scoped to the owner. Uploads are sniffed with `finfo`, stored outside `public/` under a random name, and served back with `nosniff` and a sandbox content security policy. SVG is rejected.
- Reset tokens are 32 random bytes and only the SHA-256 is stored. Mailer strips newlines and checks addresses before SMTP.
- Blog markdown escapes text and blocks `javascript:` URLs. The quiz page inserts model text with `textContent`.
- The live response carries the content security policy, `X-Content-Type-Options`, `Referrer-Policy`, `Permissions-Policy`, `COOP`, and `HSTS`. Frame sources are now `youtube-nocookie.com` and Cloudflare, in the current tree.
