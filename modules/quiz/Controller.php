<?php

declare(strict_types=1);

namespace Modules\Quiz;

use Core\ClientIp;
use Core\Db;
use Core\HttpException;
use Core\Log;
use Core\Response;
use Core\View;
use Modules\Account\Auth;
use Modules\Analytics\Store as Analytics;
use Modules\Analytics\UserAgent;
use Modules\Quiz\Llm\Client;
use Modules\Quiz\Llm\Factory;

final class Controller
{
    private ?CourseStore $store;
    private ?Analytics $analytics;

    /** Tests pass stores over in-memory databases. */
    public function __construct(?CourseStore $store = null, ?Analytics $analytics = null)
    {
        $this->store = $store;
        $this->analytics = $analytics;
    }

    /** GET /quiz: the course list. Signed-out visitors also see a note on signing in to make their own quizzes. */
    public function index(array $params = []): Response
    {
        return View::page('quiz', 'index', ['courses' => $this->store()->listed(), 'account' => Auth::user()], [
            'title' => 'Infini Quiz',
            'styles' => ['quiz/quiz.css'],
        ]);
    }

    /** GET /quiz/{course}: one course's sections and lessons, plus this browser's stats and review list for it. */
    public function course(array $params): Response
    {
        $course = $this->store()->course((string) ($params['course'] ?? ''));
        if ($course === null) {
            throw new HttpException(404, 'That course does not exist.');
        }

        return View::page('quiz', 'course', ['course' => $course], [
            'title' => $course['title'] . ' · Infini Quiz',
            'styles' => ['quiz/quiz.css'],
            'scripts' => ['quiz/stats.js', 'quiz/stats-panel.js'],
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

    /**
     * POST /quiz/{course}/{lesson}/rating  body {"question": "...", "rating": "up" | "down" | null}
     * Reports a thumbs up or down, or its removal (null), to the visitor stats
     * (modules/analytics). Counted only for a question that this session was
     * actually served for this lesson (History), so nobody can post made-up
     * questions. Bots and a signed-in admin are skipped, as for page views.
     * Always 204: the page reads nothing back, and a refusal tells a spammer nothing.
     *
     * @param array<mixed>|null $body the decoded request body (tests pass it; otherwise read from the request)
     */
    public function rating(array $params, ?array $body = null): Response
    {
        try {
            $body ??= json_decode((string) file_get_contents('php://input'), true);
            $this->recordRating($params, is_array($body) ? $body : [], time());
        } catch (\Throwable $e) {
            Log::error('Rating not recorded: ' . $e->getMessage(), 'quiz');
        }

        return new Response('', 204, ['Cache-Control' => 'no-store']);
    }

    /** @param array<mixed> $body */
    private function recordRating(array $params, array $body, int $now): void
    {
        $rating = $body['rating'] ?? null;
        $text = $body['question'] ?? null;
        $userAgent = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
        if (!array_key_exists('rating', $body) || !in_array($rating, [...Analytics::RATINGS, null], true) || !is_string($text)
            || isset($_SESSION['admin']) || UserAgent::isBot($userAgent)) {
            return;
        }

        $lesson = $this->findLesson($params);
        $question = $lesson === null ? null : History::find($_SESSION, History::key($lesson['course'], $lesson['lesson']), $text);
        if ($question === null) {
            return;
        }

        $analytics = $this->analytics ??= new Analytics();
        $who = $analytics->visitorFor(ClientIp::resolve($_SERVER), $userAgent, $now);
        $analytics->recordRating($who['visitor'], $who['consent'], [
            'course' => $lesson['course'],
            'lesson' => $lesson['lesson'],
            'lesson_title' => $lesson['title'],
            'question' => $question,
        ], $rating, $now);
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
