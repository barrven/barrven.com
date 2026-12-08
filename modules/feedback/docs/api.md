# Feedback API

`POST /api/feedback` collects feedback from other software, native or web. One endpoint serves both;
`client` says which. Feedback is reviewed at `/admin/feedback` (owner only).

## Keys

Every request needs an app key in the `X-Feedback-Key` header (401 without a valid one). Create one per
app at `/admin/feedback/keys`: it is shown once, and only its SHA-256 is stored. A key is bound to one
product: `product` in the payload must match it (403 otherwise). Revoking a key stops that app at once.

A key shipped inside an app can be extracted by a determined user, so treat it as an identifier and an
off switch, not a secret: keep it out of source control (a build secret), and revoke and replace it if it
leaks. The route is also exempt from the CSRF check (`Core\Security::CSRF_EXEMPT`), so it is protected by
size caps, content-sniffed attachments and rate limits: 10 per IP per hour, 300 per day overall and 60 per
key per hour (`FEEDBACK_LIMIT_PER_HOUR`, `FEEDBACK_LIMIT_PER_DAY`, `FEEDBACK_LIMIT_PER_KEY_HOUR` in
`.env`; 0 turns a limit off).

## Retention

Screenshots and logs are deleted 90 days after they were sent (`Retention`; it runs at most once a day,
on the next submission). The written feedback stays until you delete it in `/admin/feedback`.
`GET /api/feedback/schema` lists the fields and limits.

## Request

Either `application/json` (no files), or `multipart/form-data` with the JSON in a `payload` field and
files in `screenshot[]` (PNG, JPEG, WebP; up to 5, 5 MB each) and `logs[]` (text or JSON; up to 3,
512 KB each). Payload limit 100 KB.

| Field | Notes |
|---|---|
| `product`, `version`, `message` | Required. `product`: letters, digits, spaces, `. _ + -` |
| `client` | `native` (default) or `web` |
| `type` | `bug`, `idea`, `question`, `praise`, `other` (default) |
| `summary`, `steps`, `expected`, `actual` | Free text |
| `contact_email` | Optional, validated |
| `app_build`, `platform`, `os`, `locale`, `active_screen` | Short strings |
| `open_modules` | List of strings (max 50) |
| `custom` | Object of short key/value strings (max 20) |

Unknown fields are ignored, so newer clients keep working. Errors are always JSON: `{"error": "..."}`
with 401, 403, 413, 422 or 429 (`Retry-After` header). Success is `201 {"ok": true, "id": 12}`; a file that fails
the type check is skipped and listed in `rejected_files`.

## Example

```
curl https://barrven.com/api/feedback \
  -H "X-Feedback-Key: $FEEDBACK_KEY" \
  --form-string 'payload={"product":"Metronome","version":"2.1.0","type":"bug","message":"Crashes when I open the mixer","open_modules":["mixer"]}' \
  -F 'screenshot[]=@shot.png' -F 'logs[]=@crash.log'
```

## Unread reminder

When 5 submissions are unread, one email goes to `MAIL_TO` (or `MAIL_FROM`) with a link to the unread list
and no feedback content. It is sent once per batch: reading enough to drop below 5 re-arms it. Without
SMTP the reminder is written to `storage/logs/feedback.log`.
