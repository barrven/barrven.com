<?php

declare(strict_types=1);

namespace Modules\Quiz;

use Core\Db;
use Core\HttpException;
use Core\Log;
use Core\Request;
use Core\Response;
use Core\View;
use Modules\Account\Auth;
use Modules\Quiz\Llm\Client;
use Modules\Quiz\Llm\Factory;

/**
 * Generating a course (decisions.md D29): topic, then an outline the user edits, then one model
 * call per lesson, then publish. The page (generate.js) makes the calls one after another; each
 * finishes on the server even if the browser goes away, so reopening the page carries on.
 * Everything needs a site account, and a draft that isn't the account's own is a 404.
 */
final class DraftController
{
    public const DEFAULT_MODEL = 'claude-sonnet-5-6';   // for the anthropic provider
    private const PATH = '/quiz/generate';

    private ?\PDO $db;
    /** @var \Closure(): ?array{id:int,username:string} */
    private \Closure $account;
    private ?CourseWriter $writer;

    /** Tests pass a database, the signed-in account and a writer over a fake client. */
    public function __construct(?\PDO $db = null, ?\Closure $account = null, ?CourseWriter $writer = null)
    {
        $this->db = $db;
        $this->account = $account ?? static fn (): ?array => Auth::user();
        $this->writer = $writer;
    }

    /** GET /quiz/generate: what to write a course on, and the account's unfinished drafts. */
    public function start(array $params = []): Response
    {
        $account = ($this->account)();

        return $account === null
            ? Response::redirect(Auth::loginUrl(self::PATH))
            : $this->startPage($account['id'], ['topic' => '', 'level' => 'beginner', 'size' => 'medium']);
    }

    /** POST /quiz/generate: make the draft and go to its page, which asks for the outline. */
    public function create(array $params = []): Response
    {
        $account = ($this->account)();
        if ($account === null) {
            return Response::redirect(Auth::loginUrl(self::PATH));
        }
        $topic = CourseWriter::line($_POST['topic'] ?? '', CourseWriter::MAX_TOPIC);
        $level = Request::post('level');
        $size = Request::post('size');
        $level = isset(CourseWriter::LEVELS[$level]) ? $level : 'beginner';
        $size = isset(CourseWriter::SIZES[$size]) ? $size : 'medium';

        $error = match (true) {
            $this->writer() === null => 'Course writing is not set up on this site.',
            $topic === '' => 'Say what the course should be about.',
            // Checked before anything is paid for; publishing checks again.
            count((new CourseStore($this->db()))->ownedBy($account['id'])) >= CourseStore::MAX_OWNED
                => 'You already have ' . CourseStore::MAX_OWNED . ' courses, the most allowed. Delete one to make another.',
            default => null,
        };
        $id = $error === null ? $this->drafts()->create($account['id'], $topic, $level, $size) : null;
        if ($error === null && $id === null) {
            $error = 'You already have ' . CourseDrafts::MAX_DRAFTS . ' unfinished courses. Publish or delete one first.';
        }

        return $error === null
            ? Response::redirect(self::PATH . '/' . $id)
            : $this->startPage($account['id'], ['topic' => $topic, 'level' => $level, 'size' => $size], $error);
    }

    /** GET /quiz/generate/{draft}: the outline, the writing or the review, whichever it has reached. */
    public function show(array $params): Response
    {
        [$draft, $redirect] = $this->draft($params);

        return $redirect ?? $this->draftPage($draft);
    }

    /** GET /quiz/generate/{draft}/state: progress, for the page. */
    public function state(array $params): Response
    {
        return $this->json($params, fn (array $draft): Response => self::stateJson($draft));
    }

    /** POST /quiz/generate/{draft}/outline: have the model plan the course. */
    public function outline(array $params): Response
    {
        return $this->json($params, function (array $draft, int $userId): Response {
            $drafts = $this->drafts();
            if ($drafts->claimOutline($userId, $draft['id'])) {
                $this->work($userId, 'outline', function (CourseWriter $writer) use ($drafts, $draft, $userId): void {
                    $drafts->saveOutline($userId, $draft['id'], $writer->outline($draft['topic'], $draft['level'], $draft['size']));
                }, static fn (string $error) => $drafts->failOutline($userId, $draft['id'], $error));
            }

            return self::stateJson($drafts->get($userId, $draft['id']));
        });
    }

    /** POST /quiz/generate/{draft}/plan: the edited outline is right; set up its lessons. */
    public function plan(array $params): Response
    {
        [$draft, $redirect, $userId] = $this->draft($params);
        if ($redirect !== null) {
            return $redirect;
        }
        $sections = self::sectionsFromForm($_POST['kind'] ?? null, $_POST['row'] ?? null, $_POST['covers'] ?? null);
        try {
            $outline = CourseWriter::checkOutline($_POST['title'] ?? '', $_POST['description'] ?? '', $sections);
        } catch (\InvalidArgumentException $e) {
            $draft['title'] = Request::post('title');
            $draft['description'] = Request::post('description');
            $draft['sections'] = $sections;

            return $this->draftPage($draft, explode("\n", $e->getMessage()));
        }
        $this->drafts()->approve($userId, $draft['id'], $outline);

        return Response::redirect(self::PATH . '/' . $draft['id']);
    }

    /**
     * POST /quiz/generate/{draft}/lessons/{n}: have the model write one lesson.
     * `?rewrite=1` writes it again.
     */
    public function lesson(array $params): Response
    {
        return $this->json($params, function (array $draft, int $userId) use ($params): Response {
            $drafts = $this->drafts();
            $n = (int) ($params['lesson'] ?? 0);
            if ($drafts->claimLesson($userId, $draft['id'], $n, Request::query('rewrite') === '1')) {
                $this->work($userId, 'lesson', static function (CourseWriter $writer) use ($drafts, $draft, $n): void {
                    $drafts->saveLesson($draft['id'], $n, $writer->lesson($draft, $n));
                }, static fn (string $error) => $drafts->failLesson($draft['id'], $n, $error));
            }

            return self::stateJson($drafts->get($userId, $draft['id']));
        });
    }

    /** POST /quiz/generate/{draft}/publish: make it a private course of the account's, and drop the draft. */
    public function publish(array $params): Response
    {
        [$draft, $redirect, $userId] = $this->draft($params);
        if ($redirect !== null) {
            return $redirect;
        }
        $text = CourseDrafts::text($draft);
        if ($text === null) {
            return $this->draftPage($draft, ['Some lessons have not been written yet.']);
        }
        try {
            $course = CourseBuilder::build($draft['title'], $draft['description'], $text);
            $made = (new CourseImport($this->db()))->create($userId, 'private', $course, true);
        } catch (\InvalidArgumentException $e) {
            return $this->draftPage($draft, explode("\n", $e->getMessage()));
        }
        $this->drafts()->delete($userId, $draft['id']);

        if (Request::post('pictures') === '1') {
            $_SESSION[PictureController::START] = $made['slug'];   // that page then starts by itself, once

            return Response::redirect('/quiz/edit/' . $made['slug'] . '/pictures');
        }

        return Response::redirect('/quiz/' . $made['slug']);
    }

    /** POST /quiz/generate/{draft}/delete */
    public function delete(array $params): Response
    {
        [$draft, $redirect, $userId] = $this->draft($params);
        if ($redirect === null) {
            $this->drafts()->delete($userId, $draft['id']);
        }

        return $redirect ?? Response::redirect(self::PATH);
    }

    /**
     * The edit form's rows, in order: a "section" row starts a section and "lesson" rows go in it.
     *
     * @return list<array{title:string,lessons:list<array{title:string,covers:string}>}>
     */
    public static function sectionsFromForm(mixed $kinds, mixed $titles, mixed $covers): array
    {
        $text = static fn (mixed $list, int $i): string => is_array($list) && is_string($list[$i] ?? null) ? $list[$i] : '';
        $sections = [];
        foreach (is_array($kinds) ? array_slice(array_values($kinds), 0, 100) : [] as $i => $kind) {
            if ($kind === 'section') {
                // A section whose title was cleared is removed, and its lessons join the one above.
                if (trim($text($titles, $i)) !== '' || $sections === []) {
                    $sections[] = ['title' => $text($titles, $i), 'lessons' => []];
                }
                continue;
            }
            if ($sections === []) {
                $sections[] = ['title' => '', 'lessons' => []];
            }
            $sections[array_key_last($sections)]['lessons'][] = ['title' => $text($titles, $i), 'covers' => $text($covers, $i)];
        }

        return $sections;
    }

    /**
     * One paid model call, after the lock is taken: spend a slot, call, save. Anything that goes wrong
     * goes to $fail, which releases the lock and keeps the message for the page.
     *
     * @param 'outline'|'lesson' $kind
     * @param \Closure(CourseWriter): void $do
     * @param \Closure(string): void $fail
     */
    private function work(int $userId, string $kind, \Closure $do, \Closure $fail): void
    {
        // The call is paid for, so finish and save even if the browser has gone; and let go of the
        // session, which would otherwise hold up the visitor's other requests.
        ignore_user_abort(true);
        @set_time_limit(CourseDrafts::WRITE_TIMEOUT + 30);
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        try {
            $writer = $this->writer();
            if ($writer === null) {
                throw new CourseWriterException('Course writing is not set up on this site.');
            }
            $limits = $kind === 'outline'
                ? [self::limit('QUIZ_COURSE_OUTLINES_PER_ACCOUNT', 10), self::limit('QUIZ_COURSE_OUTLINES_PER_DAY', 50)]
                : [self::limit('QUIZ_COURSE_LESSONS_PER_ACCOUNT', 40), self::limit('QUIZ_COURSE_LESSONS_PER_DAY', 200)];
            $blocked = self::testMode() ? null : $this->drafts()->reserve($userId, $kind, ...$limits);
            if ($blocked !== null) {
                throw new CourseWriterException($blocked);
            }
            $do($writer);
        } catch (CourseWriterException $e) {
            $fail($e->getMessage());
        } catch (\Throwable $e) {
            Log::error('Course writing failed: ' . $e->getMessage(), 'quiz');
            $fail('Something went wrong. Please try again.');
        }
    }

    /**
     * @return array{0:?array<string,mixed>, 1:?Response, 2:int} the draft, or a redirect to log in; then the account id
     */
    private function draft(array $params): array
    {
        $id = (int) ($params['draft'] ?? 0);
        $account = ($this->account)();
        if ($account === null) {
            return [null, Response::redirect(Auth::loginUrl(self::PATH . '/' . $id)), 0];
        }

        return [$this->drafts()->get($account['id'], $id) ?? throw new HttpException(404, 'That course does not exist.'), null, $account['id']];
    }

    /** @param \Closure(array<string,mixed>, int): Response $then */
    private function json(array $params, \Closure $then): Response
    {
        $account = ($this->account)();
        if ($account === null) {
            return Response::json(['error' => 'You have been signed out. Sign in again to carry on.'], 401);
        }
        $draft = $this->drafts()->get($account['id'], (int) ($params['draft'] ?? 0));

        return $draft === null
            ? Response::json(['error' => 'That course does not exist.'], 404)
            : $then($draft, $account['id'])->withHeader('Cache-Control', 'no-store');
    }

    /** @param array<string,mixed>|null $draft null when it was deleted meanwhile */
    private static function stateJson(?array $draft): Response
    {
        if ($draft === null) {
            return Response::json(['error' => 'That course does not exist.'], 404);
        }

        return Response::json([
            'outline' => $draft['sections'] !== null ? 'ready' : ($draft['planning'] ? 'busy' : ($draft['error'] !== null ? 'failed' : 'waiting')),
            'elapsed' => $draft['elapsed'],
            'error' => $draft['error'],
            'lessons' => array_map(static fn (array $l): array => [
                'n' => $l['position'],
                'status' => $l['writing'] ? 'busy' : ($l['error'] !== null ? 'failed' : ($l['content'] !== null ? 'done' : 'waiting')),
                'elapsed' => $l['elapsed'],
                'error' => $l['error'],
            ], $draft['lessons']),
        ]);
    }

    /** @param array{topic:string,level:string,size:string} $values */
    private function startPage(int $userId, array $values, ?string $error = null): Response
    {
        $response = View::page('quiz', 'generate', [
            'values' => $values,
            'error' => $error,
            'drafts' => $this->drafts()->ownedBy($userId),
            'available' => $this->writer() !== null,
        ], ['title' => 'Generate a course · Infini Quiz', 'robots' => 'noindex, nofollow', 'styles' => ['quiz/quiz.css']]);
        $response->status = $error === null ? 200 : 422;

        return $response;
    }

    /**
     * @param array<string,mixed> $draft
     * @param list<string> $errors
     */
    private function draftPage(array $draft, array $errors = []): Response
    {
        $response = View::page('quiz', 'draft', ['draft' => $draft, 'errors' => $errors], [
            'title' => ($draft['title'] !== '' ? $draft['title'] : 'New course') . ' (draft) · Infini Quiz',
            'robots' => 'noindex, nofollow',
            'styles' => ['blog/blog.css', 'quiz/quiz.css'],
            'scripts' => ['quiz/generate.js'],
        ]);
        $response->status = $errors === [] ? 200 : 422;

        return $response;
    }

    private function db(): \PDO
    {
        return $this->db ??= Db::module('quiz');
    }

    private function drafts(): CourseDrafts
    {
        return new CourseDrafts($this->db());
    }

    private static function testMode(): bool
    {
        return getenv('QUIZ_MODE') === 'test';
    }

    private static function limit(string $name, int $default): int
    {
        $value = getenv($name);

        return is_string($value) && ctype_digit(trim($value)) ? (int) trim($value) : $default;
    }

    /** Null when no key is set. */
    private function writer(): ?CourseWriter
    {
        if ($this->writer === null && self::testMode()) {
            $this->writer = new CourseWriter(null, true);
        } elseif ($this->writer === null) {
            $client = self::client();
            $this->writer = $client === null ? null : new CourseWriter($client);
        }

        return $this->writer;
    }

    /**
     * The quiz's own provider and key, unless QUIZ_COURSE_PROVIDER / _API_KEY / _MODEL say otherwise. With
     * the provider set to anthropic and no key of its own, the site's Anthropic key (the etude writer's) is used.
     *
     * @return array{provider:string,key:string,model:string}
     */
    public static function config(): array
    {
        $env = static fn (string $name): string => trim((string) getenv($name));
        $quiz = strtolower($env('QUIZ_MODEL_PROVIDER')) ?: Factory::DEFAULT_PROVIDER;
        $provider = strtolower($env('QUIZ_COURSE_PROVIDER')) ?: $quiz;
        // Never one provider's key to another.
        $key = $env('QUIZ_COURSE_API_KEY') ?: ($provider === $quiz ? $env('QUIZ_API_KEY') : '');
        if ($key === '' && $provider === 'anthropic') {
            $key = $env('ETUDE_API_KEY') ?: $env('ANTHROPIC_API_KEY');
        }

        return ['provider' => $provider, 'key' => $key, 'model' => $env('QUIZ_COURSE_MODEL') ?: ($provider === 'anthropic' ? self::DEFAULT_MODEL : '')];
    }

    private static function client(): ?Client
    {
        $config = self::config();
        if ($config['key'] === '') {
            return null;
        }
        try {
            return Factory::create($config['provider'], $config['key'], $config['model'], null, APP_DEBUG,
                static fn (string $line) => Log::error($line, 'quiz'), CourseDrafts::WRITE_TIMEOUT, 'low');
        } catch (\InvalidArgumentException $e) {
            throw new HttpException(500, $e->getMessage());
        }
    }
}
