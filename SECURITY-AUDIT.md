# Security audit

First pass: 5 December 2026. Rechecked 7 December 2026, twice: first against the code through `80eebed`, then against the live server and `master` at `f848c4c`.

This is a code review plus checks against the databases, git history, the server and the public site. It is not a penetration test of logged-in production accounts. `.env` was not opened on either recheck, only its `APP_*` lines.

## Status on 7 December 2026

| Finding | Severity | Status |
| --- | --- | --- |
| Username with no password can be claimed | High | **Closed, and live.** Registration lives in `modules/account` and rejects every existing username. `/tierlist/register` redirects to `/account/register`. `tierlist.sqlite` has 3 users and none has a null password. |
| Password reset leaves other sessions signed in | Medium | **Closed, and live.** `users.session_version` is bumped on reset; `Auth::valid()` also enforces the 7-day idle and 30-day absolute limits. |
| Audit log trusts `CF-Connecting-IP` from anyone | Medium | **Closed.** Logs use `Core\ClientIp`. |
| Reset and feed links built from the `Host` header | Medium | **Closed.** `Request::baseUrl()` is used, and `APP_URL=https://barrven.com` is set. |
| Quiz prompt included text the browser sent | Medium | **Closed.** History is kept in the session. |
| Open redirect via `Location: /\host` | Low | **Closed, and live.** `GET /%5Cevil.example/` returns `301 Location: /`. `Response::redirect()` rejects `/\`. |
| Admin stats link a recorded `/\...` path | Low | **Closed in `f848c4c`.** `Collector::path()` refuses a backslash and a leading `//`. Test added. |
| HSTS without `includeSubDomains` | Low | **Closed in `f848c4c`.** The live header is `max-age=31536000; includeSubDomains`. Every subdomain of barrven.com must now work over HTTPS. |
| SQLite files world-readable (mode 644) | Low | **Closed in `f848c4c`.** Files are 640, owned by `www-data`, and `Db::module()` tightens any looser file. |
| Origin reachable without Cloudflare (Apache on 80/443, `ufw` open to all) | Low | **Closed at the provider.** A droplet-level firewall allows only Cloudflare ranges. Not verifiable from the server itself; `ufw` on the host is still open to all. |
| Root-owned log or database blocks the web server | Low | **Closed in `f848c4c`.** `Log::write()` hands a log it creates as root to the log folder's owner. See "Operations". |
| Showdown room codes, no rate limit | Low | Open, not rechecked. |
| Account enumeration (taken-username messages, forgot-password timing) | Low | Open, not rechecked. |
| `Markdown::safeUrl()` allows `//` links | Low | Open, not rechecked. Posts are files you write today. |
| No rate limit on `POST /visit` | Low | Open. Pollutes the dashboard only. |
| Static HTML under `public/assets/older/` is served without the PHP CSP | Low | Open. |
| `users.username` unique index is case-sensitive | Low | Open, schema unchanged. |

## Checked on 7 December 2026

- Live site: `/.env` and `/storage/db/admin.sqlite` return 404. `http://barrven.com/` redirects to HTTPS.
- `.env` is mode 640, root-owned, with `APP_ENV=production`, `APP_DEBUG=false`.
- Apache serves only `public/`. `deploy/apache-vhost.conf` matches `/etc/apache2/sites-available/barrven.conf`.
- Test suites, run as `www-data`: core 111, account 78, admin 49, analytics 98, quiz 197, tier list 11, all passing.
- A POST without a CSRF token shows the "session expired" page. The page says 419, but the HTTP status is 500 because 419 is not a standard status. Cosmetic, but it looks like a server error in monitoring.

## Operations

Run scripts that touch `storage/` as the web user, not root:

```text
runuser -u www-data -- php modules/quiz/tests/run.php
```

On 7 December, running the account tests as root created `storage/db/account.sqlite` owned by root. Until it was re-owned, the web server could not write to it, so sign-up and login would have failed. Logs are now handled by `Log::write()`, but a database file first created by a root process is not.

## Secrets

Unchanged from 5 December. `.env` is gitignored and was never committed.

The file had live credentials when it was first read: an Anthropic API key, an AWS SES SMTP user and its secret, and a commented `TURNSTILE_SECRET_KEY`. Those values are in that session's transcript. Rotate the API key, the SES credentials and the Turnstile secret if the transcript is stored or shared, and delete the commented line. Confirm the IAM user can only send mail. Whether this has been done is not known.

Keep `APP_URL` set. Production refuses to build a reset link if it is empty.

## What is already solid

Checked on the first pass, and still true where the rechecks touched them: auth, CSRF, SQL, uploads, path handling, markdown, mail and headers.

- Every unsafe HTTP method needs a CSRF token and a same-host `Origin`. The session cookie is `Secure`, `HttpOnly` and `SameSite=Lax`. Login calls `session_regenerate_id(true)`.
- Admin sign-in is password plus TOTP, with replay protection, a 5-attempt lockout, bcrypt and a dummy hash so missing usernames take the same time. `create-admin.php` exits unless it is the CLI. Roles fail closed.
- Queries are prepared statements, and list and file access is scoped to the owner. Uploads are sniffed with `finfo`, stored outside `public/` under a random name, and served with `nosniff` and a sandbox content security policy. SVG is rejected.
- Reset tokens and sign-up codes are stored only as SHA-256. The Mailer strips newlines and checks addresses before SMTP.
- Blog markdown escapes text and blocks `javascript:` URLs. The quiz page inserts model text with `textContent`.
- Visitor stats store the IP address and user agent only after Accept. Referrers keep the host only. The dashboard calls `Guard::require()` and escapes output.
- The live response carries the content security policy, `X-Content-Type-Options`, `Referrer-Policy`, `Permissions-Policy`, `COOP` and HSTS.
