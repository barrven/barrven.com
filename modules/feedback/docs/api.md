# Feedback API

`POST /api/feedback` collects feedback from other software, native or web. One endpoint serves both;
`client` says which. Feedback is reviewed at `/admin/feedback` (owner only).

There is no API key. The route is exempt from the CSRF check (`Core\Security::CSRF_EXEMPT`) and is
protected by size caps, content-sniffed attachments and a rate limit (10 per IP per hour, 300 per day
overall; `FEEDBACK_LIMIT_PER_HOUR` / `FEEDBACK_LIMIT_PER_DAY` in `.env`, 0 turns a limit off).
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
with 413, 422 or 429 (`Retry-After` header). Success is `201 {"ok": true, "id": 12}`; a file that fails
the type check is skipped and listed in `rejected_files`.

## Example

```
curl https://barrven.com/api/feedback \
  --form-string 'payload={"product":"Metronome","version":"2.1.0","type":"bug","message":"Crashes when I open the mixer","open_modules":["mixer"]}' \
  -F 'screenshot[]=@shot.png' -F 'logs[]=@crash.log'
```

## Unread reminder

When 5 submissions are unread, one email goes to `MAIL_TO` (or `MAIL_FROM`) with a link to the unread list
and no feedback content. It is sent once per batch: reading enough to drop below 5 re-arms it. Without
SMTP the reminder is written to `storage/logs/feedback.log`.
