<?php

declare(strict_types=1);

namespace Modules\Feedback;

use Core\ClientIp;
use Core\HttpException;
use Core\Log;
use Core\Mailer;
use Core\Request;
use Core\Response;
use Core\Upload;

/**
 * POST /api/feedback: accepts feedback from other software, native or web.
 * See docs/api.md. Callers send their app's key in X-Feedback-Key (Keys). The
 * route is exempt from the CSRF check (Core\Security::CSRF_EXEMPT), so it also
 * relies on strict size caps, content-sniffed attachments and RateLimiter.
 */
final class ApiController
{
    public const MAX_PAYLOAD = 100_000;
    public const MAX_SCREENSHOTS = 5;
    public const MAX_SCREENSHOT_BYTES = 5_000_000;
    public const MAX_LOGS = 3;
    public const MAX_LOG_BYTES = 512_000;

    private const SCREENSHOT_TYPES = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'];
    private const LOG_TYPES = ['text/plain' => 'txt', 'application/json' => 'txt'];

    public function submit(): Response
    {
        // Callers are programs, so errors are always JSON (with CORS headers so browsers can read them).
        try {
            return $this->accept();
        } catch (HttpException $e) {
            return $this->cors(Response::json(['error' => $e->getMessage() !== '' ? $e->getMessage() : 'Request refused.'], $e->getCode() ?: 400));
        }
    }

    private function accept(): Response
    {
        $store = new Store();
        $key = (new Keys($store->db()))->authenticate((string) ($_SERVER['HTTP_X_FEEDBACK_KEY'] ?? ''))
            ?? throw new HttpException(401, 'A valid X-Feedback-Key header is required.');

        $payload = $this->payload();
        $submission = Submission::validate($payload);
        if (strcasecmp($submission['product'], (string) $key['product']) !== 0) {
            throw new HttpException(403, 'This key is not for that product.');
        }
        $submission['product'] = (string) $key['product'];
        $screenshots = $this->files('screenshot', self::MAX_SCREENSHOTS, self::MAX_SCREENSHOT_BYTES);
        $logs = $this->files('logs', self::MAX_LOGS, self::MAX_LOG_BYTES);

        $limiter = new RateLimiter(
            $store->db(),
            self::envInt('FEEDBACK_LIMIT_PER_HOUR', 10),
            self::envInt('FEEDBACK_LIMIT_PER_DAY', 300),
        );
        $ip = ClientIp::resolve($_SERVER);
        $blocked = $limiter->attempt($ip);
        if ($blocked !== null) {
            return $this->cors(Response::json(['error' => 'Too many submissions. Try again later.', 'retry_after' => $blocked['retry_after']], 429)
                ->withHeader('Retry-After', (string) $blocked['retry_after']));
        }

        $keyBlocked = (new RateLimiter($store->db(), self::envInt('FEEDBACK_LIMIT_PER_KEY_HOUR', 60), 0, null, 'key'))->attempt((string) $key['id']);
        if ($keyBlocked !== null) {
            return $this->cors(Response::json(['error' => 'Too many submissions for this key. Try again later.', 'retry_after' => $keyBlocked['retry_after']], 429)
                ->withHeader('Retry-After', (string) $keyBlocked['retry_after']));
        }

        $id = $store->add($submission, hash('sha256', $ip), null, (int) $key['id']);

        $dir = STORAGE_ROOT . '/uploads/feedback';
        $rejected = [];
        foreach ([['screenshot', $screenshots, self::SCREENSHOT_TYPES], ['log', $logs, self::LOG_TYPES]] as [$kind, $files, $types]) {
            foreach ($files as $file) {
                $stored = Upload::store($file, $dir, $types);
                if ($stored === null) {
                    $rejected[] = (string) $file['name'];
                    continue;
                }
                $store->addAttachment($id, $kind, (string) $file['name'], $stored, (string) Upload::detectType($dir . '/' . $stored), (int) $file['size']);
            }
        }

        $this->remind($store);
        $this->tidy($store, $dir);

        $reply = ['ok' => true, 'id' => $id];
        if ($rejected !== []) {
            $reply['rejected_files'] = $rejected;
        }

        return $this->cors(Response::json($reply, 201));
    }

    /** CORS preflight for browser callers. No credentials are involved, so any origin may call. */
    public function preflight(): Response
    {
        return $this->cors(new Response('', 204, [
            'Access-Control-Allow-Methods' => 'POST, OPTIONS',
            'Access-Control-Allow-Headers' => 'Content-Type, X-Feedback-Key',
            'Access-Control-Max-Age' => '86400',
        ]));
    }

    /** The accepted fields and limits, so clients can check themselves. */
    public function schema(): Response
    {
        return $this->cors(Response::json([
            'schema_version' => Submission::SCHEMA_VERSION,
            'endpoint' => 'POST /api/feedback',
            'auth' => 'X-Feedback-Key header (one key per app; the key fixes the product)',
            'content_types' => ['application/json', 'multipart/form-data (JSON in a "payload" field, files in "screenshot[]" and "logs[]")'],
            'required' => ['product', 'version', 'message'],
            'optional' => ['client', 'type', 'summary', 'steps', 'expected', 'actual', 'contact_email', 'app_build',
                'platform', 'os', 'locale', 'active_screen', 'open_modules', 'custom'],
            'enums' => ['client' => Submission::CLIENTS, 'type' => Submission::TYPES],
            'limits' => [
                'screenshots' => ['max' => self::MAX_SCREENSHOTS, 'max_bytes' => self::MAX_SCREENSHOT_BYTES, 'types' => array_keys(self::SCREENSHOT_TYPES)],
                'logs' => ['max' => self::MAX_LOGS, 'max_bytes' => self::MAX_LOG_BYTES, 'types' => ['text/plain', 'application/json']],
                'payload_bytes' => self::MAX_PAYLOAD,
                'open_modules' => Submission::MAX_MODULES,
                'custom_entries' => Submission::MAX_CUSTOM,
            ],
        ]));
    }

    /** @return mixed decoded JSON payload */
    private function payload(): mixed
    {
        $type = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
        $raw = str_starts_with($type, 'application/json')
            ? (string) file_get_contents('php://input', false, null, 0, self::MAX_PAYLOAD + 1)
            : $_POST['payload'] ?? null;

        if (!is_string($raw) || $raw === '') {
            throw new HttpException(422, 'Send the feedback as JSON, or as a "payload" field in multipart/form-data.');
        }
        if (strlen($raw) > self::MAX_PAYLOAD) {
            throw new HttpException(413, 'The payload is too large.');
        }
        try {
            return json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new HttpException(422, 'The payload is not valid JSON.');
        }
    }

    /**
     * Uploaded files for one field, checked for count and size before anything is stored.
     *
     * @return list<array{name:string, tmp_name:string, error:int, size:int}>
     */
    private function files(string $field, int $maxCount, int $maxBytes): array
    {
        $files = Upload::normalize($_FILES[$field] ?? $_FILES[$field . '[]'] ?? null);
        $files = array_values(array_filter($files, static fn (array $f): bool => $f['error'] !== UPLOAD_ERR_NO_FILE));
        if (count($files) > $maxCount) {
            throw new HttpException(422, "At most $maxCount \"$field\" files are accepted.");
        }
        foreach ($files as $file) {
            if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE || $file['size'] > $maxBytes) {
                throw new HttpException(413, "A \"$field\" file is larger than " . intdiv($maxBytes, 1000) . ' KB.');
            }
        }

        return $files;
    }

    private static function envInt(string $name, int $default): int
    {
        $value = getenv($name);

        return $value === false || $value === '' ? $default : (int) $value;
    }

    /** Deletes attachments older than 90 days (at most once a day). Never fails the submission. */
    private function tidy(Store $store, string $dir): void
    {
        try {
            Retention::run($store, $dir);
        } catch (\Throwable $e) {
            Log::error('Feedback cleanup failed: ' . $e->getMessage(), 'feedback');
        }
    }

    /** Emails the owner once when the unread count reaches the threshold. Never fails the submission. */
    private function remind(Store $store): void
    {
        try {
            if (!$store->reminderDue()) {
                return;
            }
            $count = $store->unreadCount();
            $link = Request::baseUrl() . '/admin/feedback?unread=1';
            $body = "$count feedback submissions are waiting unread.\n\nOpen them: $link\n";

            if (!Mailer::isConfigured()) {
                Log::info("Feedback reminder (SMTP not configured): $count unread. $link", 'feedback');

                return;
            }
            try {
                Mailer::send((string) (getenv('MAIL_TO') ?: Mailer::from()), "$count unread feedback submissions", $body);
            } catch (\Throwable $e) {
                $store->reminderFailed();
                Log::error('Feedback reminder failed: ' . $e->getMessage(), 'feedback');
            }
        } catch (\Throwable $e) {
            Log::error('Feedback reminder check failed: ' . $e->getMessage(), 'feedback');
        }
    }

    private function cors(Response $response): Response
    {
        return $response->withHeader('Access-Control-Allow-Origin', '*');
    }
}
