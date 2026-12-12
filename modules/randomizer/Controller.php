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

        $response = View::page('randomizer', 'index', ['jazz' => $this->jazz(), 'state' => $state], [
            'title' => 'Scale Randomizer: random scales with sheet music',
            'description' => 'Random scales to play from memory, with suggested articulations, arpeggios, sheet music and playback. A CF Audition layout of four scales with a progress bar, and a custom layout where you choose the scale types, including jazz scales, the keys and how many.',
            'styles' => ['randomizer/randomizer.css'],
            'scripts' => [
                'randomizer/vendor/opensheetmusicdisplay-1.9.0.min.js',
                'randomizer/randomizer.js',
                'randomizer/player.js',
                'randomizer/builder.js',
                'randomizer/feedback.js',
            ],
        ]);

        return $state === null ? $response : $response->withHeader('Cache-Control', 'private, no-store');
    }

    private function states(): StateStore
    {
        return new StateStore(Db::module('randomizer'));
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
