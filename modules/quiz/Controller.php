<?php

declare(strict_types=1);

namespace Modules\Quiz;

use Core\ClientIp;
use Core\Db;
use Core\HttpException;
use Core\Log;
use Core\Response;
use Core\View;
use Modules\Quiz\Llm\Client;
use Modules\Quiz\Llm\Factory;

final class Controller
{
    private ?CourseStore $store;

    /** @param CourseStore|null $store tests pass one over an in-memory database */
    public function __construct(?CourseStore $store = null)
    {
        $this->store = $store;
    }

    /** GET /quiz: the course list, plus the browser's stats and review list. */
    public function index(array $params = []): Response
    {
        return View::page('quiz', 'index', ['courses' => $this->store()->listed()], [
            'title' => 'Infini Quiz',
            'styles' => ['quiz/quiz.css'],
            'scripts' => ['quiz/stats.js', 'quiz/stats-panel.js'],
        ]);
    }

    /** GET /quiz/{course}: one course's sections and lessons. */
    public function course(array $params): Response
    {
        $course = $this->store()->course((string) ($params['course'] ?? ''));
        if ($course === null) {
            throw new HttpException(404, 'That course does not exist.');
        }

        return View::page('quiz', 'course', ['course' => $course], [
            'title' => $course['title'] . ' · Infini Quiz',
            'styles' => ['quiz/quiz.css'],
        ]);
    }

    /** GET /quiz/{course}/{lesson}: the quiz for one lesson. */
    public function lesson(array $params): Response
    {
        $lesson = $this->findLesson($params);
        if ($lesson === null) {
            throw new HttpException(404, 'That course or lesson does not exist.');
        }

        return View::page('quiz', 'lesson', [
            'lesson' => $lesson,
            'testMode' => getenv('QUIZ_MODE') === 'test',
        ], [
            'title' => $lesson['title'] . ' · Infini Quiz',
            'styles' => ['quiz/quiz.css'],
            'scripts' => ['quiz/stats.js', 'quiz/quiz.js'],
        ]);
    }

    /**
     * POST /quiz/{course}/{lesson}/question  (no body needed; one sent is ignored)
     * Returns one question as JSON. CSRF is checked for every POST by Core\App.
     * The questions already asked come from the session (History), never from
     * the request, so a visitor can't put text of their own into the prompt.
     */
    public function question(array $params): Response
    {
        $testMode = getenv('QUIZ_MODE') === 'test';
        $lesson = $this->findLesson($params);
        if ($lesson === null) {
            return Response::json(['error' => 'Unknown course or lesson.'], 404);
        }
        $llm = $testMode ? null : $this->client();

        // Only real provider calls cost money, so only they are rate limited.
        // Unknown lessons and a missing key fail without using a slot.
        if ($llm !== null) {
            $blocked = $this->limiter()->attempt(ClientIp::resolve($_SERVER));
            if ($blocked !== null) {
                return Response::json(['error' => RateLimiter::message($blocked), 'retry_after' => $blocked['retry_after']], 429)
                    ->withHeader('Retry-After', (string) $blocked['retry_after']);
            }
        }

        $key = History::key($lesson['course'], $lesson['lesson']);
        [$status, $payload] = (new QuizGenerator($llm, $testMode))->generate($lesson, History::get($_SESSION, $key));

        if ($status === 200 && is_string($payload['questionText'] ?? null)) {
            History::add($_SESSION, $key, $payload['questionText']);
        }

        return Response::json($payload, $status);
    }

    private function store(): CourseStore
    {
        return $this->store ??= new CourseStore(Db::module('quiz'));
    }

    /** @return array<string,mixed>|null the lesson named by the route's slugs, if it is visible */
    private function findLesson(array $params): ?array
    {
        return $this->store()->lesson((string) ($params['course'] ?? ''), (string) ($params['lesson'] ?? ''));
    }

    /** Limits from QUIZ_LIMIT_PER_HOUR (per visitor, default 30) and QUIZ_LIMIT_PER_DAY (everyone, default 300). 0 = off. */
    private function limiter(): RateLimiter
    {
        return new RateLimiter(
            Db::module('quiz'),
            self::limit('QUIZ_LIMIT_PER_HOUR', 30),
            self::limit('QUIZ_LIMIT_PER_DAY', 300),
        );
    }

    private static function limit(string $env, int $default): int
    {
        $value = getenv($env);

        return is_string($value) && preg_match('/^\d+$/', trim($value)) ? (int) trim($value) : $default;
    }

    /**
     * The LLM client from QUIZ_MODEL_PROVIDER, QUIZ_MODEL and QUIZ_API_KEY,
     * or null when no key is set.
     */
    private function client(): ?Client
    {
        $apiKey = (string) getenv('QUIZ_API_KEY');
        if ($apiKey === '') {
            return null;
        }

        try {
            return Factory::create(
                (string) getenv('QUIZ_MODEL_PROVIDER'),
                $apiKey,
                (string) getenv('QUIZ_MODEL'),
                null,
                APP_DEBUG,
                static fn (string $line) => Log::error($line, 'quiz'),
            );
        } catch (\InvalidArgumentException $e) {
            throw new HttpException(500, $e->getMessage());
        }
    }
}
