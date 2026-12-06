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
use Modules\Quiz\Llm\Client;
use Modules\Quiz\Llm\Factory;

final class Controller
{
    /** Course picker. Signed-out visitors also see a note on signing in to make their own quizzes. */
    public function index(): Response
    {
        return View::page('quiz', 'index', ['courses' => (new Courses())->all(), 'account' => Auth::user()], [
            'title' => 'Infini Quiz',
            'styles' => ['quiz/quiz.css'],
            'scripts' => ['quiz/stats.js', 'quiz/picker.js', 'quiz/stats-panel.js'],
        ]);
    }

    /** Quiz page for one lesson: /quiz/lesson?course=<folder>&detail=<lesson title>. */
    public function lesson(): Response
    {
        $lesson = (new Courses())->lesson(
            (string) ($_GET['course'] ?? ''),
            (string) ($_GET['detail'] ?? ''),
        );
        if ($lesson === null) {
            throw new HttpException(404, 'That course or lesson does not exist.');
        }

        return View::page('quiz', 'lesson', [
            'lesson' => $lesson,
            'testMode' => getenv('QUIZ_MODE') === 'test',
        ], [
            'title' => 'Infini Quiz',
            'styles' => ['quiz/quiz.css'],
            'scripts' => ['quiz/stats.js', 'quiz/quiz.js'],
        ]);
    }

    /**
     * POST /quiz/api/question?course=&detail=  (no body needed; one sent is ignored)
     * Returns one question as JSON. CSRF is checked for every POST by Core\App.
     * The questions already asked come from the session (History), never from
     * the request, so a visitor can't put text of their own into the prompt.
     */
    public function question(): Response
    {
        $testMode = getenv('QUIZ_MODE') === 'test';
        $courses = new Courses();
        $lesson = $courses->lesson((string) ($_GET['course'] ?? ''), (string) ($_GET['detail'] ?? ''));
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

        $key = History::key($lesson['course'], $lesson['detail']);
        [$status, $payload] = (new QuizGenerator($courses, $llm, $testMode))
            ->generate($lesson['course'], $lesson['detail'], History::get($_SESSION, $key));

        if ($status === 200 && is_string($payload['questionText'] ?? null)) {
            History::add($_SESSION, $key, $payload['questionText']);
        }

        return Response::json($payload, $status);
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
