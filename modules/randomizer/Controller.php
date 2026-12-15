<?php

declare(strict_types=1);

namespace Modules\Randomizer;

use Core\ClientIp;
use Core\HttpException;
use Core\Request;
use Core\Response;
use Core\Turnstile;
use Core\View;
use Core\Db;
use Core\Log;
use Modules\Account\Auth;
use Modules\Feedback\ApiController;
use Modules\Feedback\RateLimiter;
use Modules\Feedback\Store;
use Modules\Feedback\Submission;

final class Controller
{
    private const MXML_DIR = __DIR__ . '/data/mxml';

    public function index(): Response
    {
        // A signed-in account's saved state goes into the page (the page's scripts read it before anything else)
        $account = Auth::user();
        $state = $account === null ? null : json_encode((object) $this->states()->load((int) $account['id']), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $etudes = $account === null ? '[]' : json_encode($this->library()->list((int) $account['id']), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        $response = View::page('randomizer', 'index', ['jazz' => $this->jazz(), 'state' => $state, 'etudes' => $etudes], [
            'title' => 'Scale Randomizer: random scales with sheet music',
            'description' => 'Random scales to play from memory, with suggested articulations, arpeggios, sheet music and playback. A CF Audition layout of four scales with a progress bar, and a custom layout where you choose the scale types, including jazz scales, the keys and how many.',
            'styles' => ['randomizer/randomizer.css'],
            'scripts' => [
                'randomizer/vendor/opensheetmusicdisplay-1.9.0.min.js',
                'randomizer/pdf.js',
                'randomizer/randomizer.js',
                'randomizer/player.js',
                'randomizer/builder.js',
                'randomizer/etude.js',
                'randomizer/feedback.js',
            ],
        ]);

        return $state === null ? $response : $response->withHeader('Cache-Control', 'private, no-store');
    }

    private function states(): StateStore
    {
        return new StateStore(Db::module('randomizer'));
    }

    private function library(): EtudeLibrary
    {
        return new EtudeLibrary(Db::module('randomizer'));
    }

    /**
     * POST /randomizer/etudes {job}: saves one of the account's finished etudes to its account ("Save to my etudes").
     * The etude is taken from the job the server kept (EtudeJobs, a day), never from MusicXML the page sends.
     */
    public function saveEtude(): Response
    {
        $account = Auth::user() ?? throw new HttpException(401, 'Sign in to save etudes to your account.');
        $userId = (int) $account['id'];
        $jobId = Request::json()['job'] ?? null;
        $job = EtudeJobs::validId($jobId) ? (new EtudeJobs(Db::module('randomizer')))->get($jobId, $userId) : null;
        if ($job === null || $job['status'] !== 'done' || $job['result'] === null) {
            throw new HttpException(404, 'This etude can no longer be saved: an etude can be saved for a day after it is written.');
        }

        return Response::json($this->library()->save($userId, $jobId, $job['result']), 201);
    }

    /** GET /randomizer/etudes/{id}: one of the account's saved etudes, with its music. */
    public function savedEtude(array $params): Response
    {
        $account = Auth::user() ?? throw new HttpException(401, 'Sign in to see your saved etudes.');
        $etude = $this->library()->get((int) $params['id'], (int) $account['id'])
            ?? throw new HttpException(404, 'That etude was not found. It may have been deleted.');

        return Response::json($etude)->withHeader('Cache-Control', 'private, no-store');
    }

    /** POST /randomizer/etudes/{id}/delete: deletes one of the account's saved etudes. */
    public function deleteEtude(array $params): Response
    {
        $account = Auth::user() ?? throw new HttpException(401, 'Sign in to change your saved etudes.');
        if (!$this->library()->delete((int) $params['id'], (int) $account['id'])) {
            throw new HttpException(404, 'That etude was not found. It may have been deleted already.');
        }

        return Response::json(['ok' => true]);
    }

    /** POST /randomizer/state {changes: {name: string|null}}: save a signed-in account's settings (see StateStore). */
    public function saveState(): Response
    {
        $account = Auth::user() ?? throw new HttpException(401, 'Sign in to save to your account.');
        $changes = Request::json()['changes'] ?? null;
        if (!is_array($changes)) {
            throw new HttpException(422, 'Nothing to save.');
        }
        $this->states()->apply((int) $account['id'], $changes);

        return Response::json(['ok' => true]);
    }

    /**
     * POST /randomizer/etude {id, scales: [...], variation: 0-4}: an etude written by Claude from the scales of the Custom set,
     * as MusicXML for both clefs. Signed-in site accounts only, rate limited per account and overall
     * (EtudeLimiter). The request's scales are checked against fixed lists and the prompt is written from those
     * (EtudePrompt); the model's MusicXML is never sent on as it is: EtudeXml reads the notes out of it and
     * writes a new score. ETUDE_MODE=test answers with data/etude-sample.musicxml instead of calling the API.
     *
     * The page names the job (`id`, random). The result is kept (EtudeJobs) and the work carries on even if the
     * browser goes away, so when the connection drops during the minute the model takes (a phone locking its
     * screen or switching apps, Cloudflare's 100 s limit), the page collects it with GET /randomizer/etude/{id}.
     */
    public function etude(): Response
    {
        $account = Auth::user() ?? throw new HttpException(401, 'Sign in to have an etude written for you.');
        $userId = (int) $account['id'];
        $data = Request::json();
        $id = $data['id'] ?? null;
        if (!EtudeJobs::validId($id)) {
            throw new HttpException(422, 'Please reload the page and try again.');
        }
        $prompt = EtudePrompt::fromRequest($data['scales'] ?? null, json_decode($this->jazz(), true) ?: [], $data['variation'] ?? null);

        $test = getenv('ETUDE_MODE') === 'test';
        $apiKey = (string) (getenv('ETUDE_API_KEY') ?: getenv('ANTHROPIC_API_KEY'));
        if (!$test && $apiKey === '') {
            throw new HttpException(503, 'Etudes are not available yet.');
        }

        $db = Db::module('randomizer');
        $jobs = new EtudeJobs($db);
        // The same job sent twice (a retry after a dropped connection) is answered from what is kept, never paid twice
        if ($jobs->get($id, $userId) !== null) {
            return $this->jobResponse($jobs->get($id, $userId));
        }

        $blocked = (new EtudeLimiter($db, self::limit('ETUDE_LIMIT_PER_HOUR', 5), self::limit('ETUDE_LIMIT_PER_DAY', 100)))
            ->attempt($userId);
        if ($blocked !== null) {
            return Response::json(['error' => EtudeLimiter::message($blocked), 'retry_after' => $blocked['retry_after']], 429)
                ->withHeader('Retry-After', (string) $blocked['retry_after']);
        }
        if (!$jobs->start($id, $userId)) {
            throw new HttpException(422, 'Please reload the page and try again.');
        }

        // Waiting for the model can take a minute: keep going if the browser disconnects meanwhile (the result is
        // kept for it), don't let PHP's time limit end the call (on Windows it counts waiting time), and release
        // the session lock so the page's other requests, including the GET that collects this job, aren't held up.
        ignore_user_abort(true);
        @set_time_limit(EtudeClient::TIMEOUT + 30);
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        try {
            $reply = $test
                ? (string) file_get_contents(__DIR__ . '/data/etude-sample.musicxml')
                : (new EtudeClient(
                    $apiKey,
                    trim((string) getenv('ETUDE_MODEL')) ?: EtudeClient::DEFAULT_MODEL,
                    null,
                    static fn (string $line) => Log::error($line, 'randomizer'),
                ))->write($prompt->system(), $prompt->user());
            $events = EtudeXml::read($reply);
            $result = [
                'title' => 'Etude',
                'sections' => $prompt->sections,
                'bass' => EtudeXml::write($events, 'Etude', false),
                'treble' => EtudeXml::write($events, 'Etude', true),
            ];
        } catch (EtudeException $e) {
            if (!$test) {
                Log::error('Etude not made: ' . $e->getMessage(), 'randomizer');
            }
            $jobs->fail($id, $userId, $e->getMessage());
            throw new HttpException(500, $e->getMessage());
        } catch (\Throwable $e) {
            $jobs->fail($id, $userId, 'The etude could not be written just now. Please try again later.');
            throw $e;
        }
        $jobs->finish($id, $userId, $result);

        return Response::json(['status' => 'done'] + $result)->withHeader('Cache-Control', 'no-store');
    }

    /** GET /randomizer/etude/{id}: the state of one of the account's etudes (pending, done with the etude, or failed). */
    public function etudeJob(array $params): Response
    {
        $account = Auth::user() ?? throw new HttpException(401, 'Sign in to have an etude written for you.');
        $job = EtudeJobs::validId($params['id'] ?? null) ? (new EtudeJobs(Db::module('randomizer')))->get($params['id'], (int) $account['id']) : null;
        if ($job === null) {
            throw new HttpException(404, 'That etude was not found. Please write a new one.');
        }

        return $this->jobResponse($job);
    }

    /** @param array{status:string, result:?array<string,mixed>, error:?string} $job */
    private function jobResponse(array $job): Response
    {
        $body = match (true) {
            $job['status'] === 'done' && $job['result'] !== null => ['status' => 'done'] + $job['result'],
            $job['status'] === 'pending' => ['status' => 'pending'],
            default => ['status' => 'failed', 'error' => $job['error'] ?? 'The etude could not be written. Please try again.'],
        };

        return Response::json($body)->withHeader('Cache-Control', 'no-store');
    }

    /** A whole-number limit from the environment; 0 turns it off, anything unreadable uses the default. */
    private static function limit(string $env, int $default): int
    {
        $value = getenv($env);

        return is_string($value) && preg_match('/^\d+$/', trim($value)) === 1 ? (int) trim($value) : $default;
    }

    /** The jazz scale types and the roots they are spelled on, written by bin/make-jazz.php. */
    private function jazz(): string
    {
        $json = @file_get_contents(__DIR__ . '/data/jazz.json');

        return is_string($json) && json_decode($json) !== null ? $json : '{"types":[]}';
    }

    /**
     * POST /randomizer/feedback: the page's "Send feedback" form. It lands in the same inbox as the feedback API
     * (/admin/feedback) under the product "Scale Randomizer". Same-site only (CSRF-checked), with a hidden
     * honeypot field, its own rate limits and the Cloudflare Turnstile check, so no API key is needed in the page.
     * Every refusal that happens before the Turnstile check says the token is still unused (see feedback.js).
     */
    public function feedback(): Response
    {
        $data = Request::json();
        $field = static fn (string $key, int $max): string => is_string($data[$key] ?? null) ? mb_substr(trim($data[$key]), 0, $max) : '';

        if ($field('website', 100) !== '') {
            return Response::json(['ok' => true]);   // a robot filled the hidden field: pretend it worked
        }

        $refuse = static fn (int $status, string $text): HttpException => new HttpException($status, $text, ['captcha' => 'unused']);

        $message = $field('message', 5000);
        if ($message === '') {
            throw $refuse(422, 'Please write your feedback.');
        }
        if (mb_strlen((string) ($data['message'] ?? '')) > 5000) {
            throw $refuse(422, 'Feedback can be at most 5000 characters.');
        }
        $type = $field('type', 20);
        $email = $field('email', 200);
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw $refuse(422, 'That email address does not look right. Leave it empty if you prefer.');
        }
        $screen = $field('screen', 40);
        $clef = $field('clef', 10);

        $submission = Submission::validate([
            'product' => 'Scale Randomizer',
            'version' => 'web',
            'client' => 'web',
            'type' => in_array($type, Submission::TYPES, true) ? $type : 'other',
            'message' => $message,
            'contact_email' => $email,
            'active_screen' => in_array($screen, ['CF Audition', 'Custom'], true) ? $screen : '',
            'custom' => in_array($clef, ['bass', 'treble'], true) ? ['clef' => $clef] : [],
        ]);

        $store = new Store();
        $ip = ClientIp::resolve($_SERVER);
        $blocked = (new RateLimiter($store->db(), 5, 100, null, 'randomizer'))->attempt($ip);
        if ($blocked !== null) {
            throw $refuse(429, 'Too much feedback just now. Please try again later.');
        }

        Turnstile::verify($field('turnstile', 2100), 'randomizer');

        $store->add($submission, hash('sha256', $ip));
        (new ApiController())->remind($store);

        return Response::json(['ok' => true], 201);
    }

    /** One MusicXML file, by name. The route pattern already restricts the characters. */
    public function sheet(array $params): Response
    {
        $dir = realpath(self::MXML_DIR);
        $path = $dir === false ? false : realpath($dir . '/' . basename($params['file']));

        if ($path === false || dirname($path) !== $dir || !is_file($path)) {
            throw new HttpException(404, 'Sheet music not found');
        }

        return Response::file($path, 'application/vnd.recordare.musicxml+xml; charset=UTF-8', [
            'Cache-Control' => 'public, max-age=86400',
        ]);
    }
}
