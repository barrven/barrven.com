<?php

declare(strict_types=1);

namespace Modules\Quiz;

use Core\ClientIp;
use Core\Db;
use Core\HttpException;
use Core\Log;
use Core\Request;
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
    /** @var \Closure(): ?array{id:int,username:string} */
    private \Closure $accountFn;
    private ?\PDO $db;
    private bool $accountLoaded = false;
    /** @var array{id:int,username:string}|null */
    private ?array $account = null;

    /**
     * Tests pass stores over in-memory databases, and a closure that returns
     * the signed-in account (default: Modules\Account\Auth::user()). `$db` is
     * the database behind `$store`, for creating courses.
     */
    public function __construct(?CourseStore $store = null, ?Analytics $analytics = null, ?\Closure $account = null, ?\PDO $db = null)
    {
        $this->db = $db;
        $this->store = $store;
        $this->analytics = $analytics;
        $this->accountFn = $account ?? static fn (): ?array => Auth::user();
    }

    /** GET /quiz: the public course list (built-in and public user courses) with `?q=` search. Signed-out visitors see a note on signing in to make quizzes; signed-in ones see their own courses. */
    public function index(array $params = []): Response
    {
        $account = $this->account();
        $search = mb_substr(Request::query('q'), 0, CourseStore::SEARCH_MAX_LENGTH);

        return View::page('quiz', 'index', [
            'courses' => $this->store()->listed($search),
            'search' => $search,
            'account' => $account,
            'owned' => $account === null ? [] : $this->store()->ownedBy($account['id']),
            'maxOwned' => CourseStore::MAX_OWNED,
        ], [
            'title' => 'Infini Quiz: practice questions for any lesson',
            'description' => 'Pick a course and lesson and get an endless stream of multiple-choice practice questions, each with an explanation. Includes CompTIA A+ Core 1.',
            'styles' => ['quiz/quiz.css'],
            'scripts' => ['quiz/search.js'],
        ]);
    }

    /** GET /quiz/{course}: one course's sections and lessons, plus this browser's stats and review list for it. */
    public function course(array $params): Response
    {
        $course = $this->store()->course((string) ($params['course'] ?? ''), $this->viewerId());
        if ($course === null) {
            throw new HttpException(404, 'That course does not exist.');
        }

        return View::page('quiz', 'course', ['course' => $course, 'shareUrl' => Request::baseUrl() . '/quiz/' . $course['slug']], [
            'title' => $course['title'] . ' · Infini Quiz',
            'description' => $course['description'] !== '' ? $course['description'] : 'Practice questions for ' . $course['title'] . ', on Infini Quiz.',
            // Only the built-in courses are worth a search result; a visitor's own course is theirs (or shared by link).
            'robots' => $course['builtin'] ? null : 'noindex, nofollow',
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
            // A generated-question page with little text of its own; the course page is the one to find.
            'robots' => 'noindex, follow',
            'styles' => ['quiz/quiz.css'],
            'scripts' => ['quiz/stats.js', 'quiz/quiz.js'],
        ]);
    }

    /** GET /quiz/new: the form for making a course from pasted text. Needs a site account. */
    public function newCourse(array $params = []): Response
    {
        return $this->account() === null
            ? Response::redirect(Auth::loginUrl('/quiz/new'))
            : $this->form(['title' => '', 'description' => '', 'visibility' => 'private', 'text' => ''], []);
    }

    /**
     * POST /quiz/new: build a course from the pasted text (CourseBuilder) and
     * store it as the account's own, private or public (D21). A problem with
     * the text shows the form again with what was typed.
     */
    public function create(array $params = []): Response
    {
        $account = $this->account();
        if ($account === null) {
            return Response::redirect(Auth::loginUrl('/quiz/new'));
        }

        $values = [
            'title' => Request::post('title'),
            'description' => Request::post('description'),
            'visibility' => Request::post('visibility', 'private') === 'public' ? 'public' : 'private',
            // Not trimmed: the author's text is kept as typed.
            'text' => is_string($_POST['text'] ?? null) ? $_POST['text'] : '',
        ];

        try {
            // An attached file (D25) takes the place of the pasted text.
            $values['text'] = CourseFile::fromUpload($_FILES['file'] ?? null) ?? $values['text'];
            $course = CourseBuilder::build($values['title'], $values['description'], $values['text']);
            $made = (new CourseImport($this->db()))->create($account['id'], $values['visibility'], $course);
        } catch (\InvalidArgumentException $e) {
            return $this->form($values, explode("\n", $e->getMessage()), 422);
        }

        return Response::redirect('/quiz/' . $made['slug']);
    }

    /** GET /quiz/edit/{course}: the owner's course as editable text. Anyone else gets the same 404 as for a missing course. */
    public function edit(array $params): Response
    {
        $account = $this->account();
        $slug = (string) ($params['course'] ?? '');
        if ($account === null) {
            return Response::redirect(Auth::loginUrl('/quiz/edit/' . $slug));
        }
        $course = $this->store()->ownedExport($account['id'], $slug);
        if ($course === null) {
            throw new HttpException(404, 'That course does not exist.');
        }

        return $this->form([
            'title' => $course['title'],
            'description' => $course['description'],
            'visibility' => 'private',
            'text' => CourseBuilder::toText($course),
        ], [], 200, $slug);
    }

    /**
     * POST /quiz/edit/{course}: rebuild the owner's course from the edited text (D22).
     * The slug, visibility and owner stay; a problem with the text shows the form
     * again with what was typed.
     */
    public function update(array $params): Response
    {
        $account = $this->account();
        $slug = (string) ($params['course'] ?? '');
        if ($account === null) {
            return Response::redirect(Auth::loginUrl('/quiz/edit/' . $slug));
        }

        $values = [
            'title' => Request::post('title'),
            'description' => Request::post('description'),
            'visibility' => 'private',
            // Not trimmed: the author's text is kept as typed.
            'text' => is_string($_POST['text'] ?? null) ? $_POST['text'] : '',
        ];

        try {
            // An attached file (D25) takes the place of the pasted text.
            $values['text'] = CourseFile::fromUpload($_FILES['file'] ?? null) ?? $values['text'];
            $course = CourseBuilder::build($values['title'], $values['description'], $values['text']);
            $result = (new CourseImport($this->db()))->update($account['id'], $slug, $course);
        } catch (\InvalidArgumentException $e) {
            // Checked here too, so a course that isn't theirs never shows a form.
            if ($this->store()->ownedExport($account['id'], $slug) === null) {
                throw new HttpException(404, 'That course does not exist.');
            }

            return $this->form($values, explode("\n", $e->getMessage()), 422, $slug);
        }
        if ($result === null) {
            throw new HttpException(404, 'That course does not exist.');
        }

        return Response::redirect('/quiz/' . $slug);
    }

    /** POST /quiz/{course}/visibility: the owner makes the course private or public. */
    public function visibility(array $params): Response
    {
        $account = $this->account();
        if ($account === null) {
            return Response::redirect(Auth::loginUrl('/quiz'));
        }
        $slug = (string) ($params['course'] ?? '');
        if (!$this->store()->setVisibility($account['id'], $slug, Request::post('visibility'))) {
            throw new HttpException(404, 'That course does not exist.');
        }

        return Response::redirect('/quiz/' . $slug);
    }

    /** POST /quiz/{course}/delete: the owner deletes the course and its lessons. */
    public function delete(array $params): Response
    {
        $account = $this->account();
        if ($account === null) {
            return Response::redirect(Auth::loginUrl('/quiz'));
        }
        if (!$this->store()->delete($account['id'], (string) ($params['course'] ?? ''))) {
            throw new HttpException(404, 'That course does not exist.');
        }

        return Response::redirect('/quiz');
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

    /**
     * @param array{title:string,description:string,visibility:string,text:string} $values
     * @param list<string> $errors
     * @param string|null $editing the slug of the course being edited, or null for a new one
     */
    private function form(array $values, array $errors, int $status = 200, ?string $editing = null): Response
    {
        $response = View::page('quiz', 'new', ['values' => $values, 'errors' => $errors, 'editing' => $editing, 'limits' => [
            'lesson' => CourseBuilder::MAX_LESSON_CHARS,
            'total' => CourseBuilder::MAX_TOTAL_CHARS,
            'lessons' => CourseBuilder::MAX_LESSONS,
            'fileMb' => CourseFile::MAX_BYTES / 1_000_000,
        ], 'prompt' => $editing === null ? [
            // The "Have an AI write the text" box (D24): filled here for no-JS, refilled live by course-prompt.js.
            'template' => CoursePrompt::template(),
            'text' => CoursePrompt::render($values['title'], $values['description']),
        ] : null], [
            'title' => ($editing === null ? 'New course' : 'Edit course') . ' · Infini Quiz',
            'robots' => 'noindex, nofollow',
            'styles' => ['quiz/quiz.css'],
            'scripts' => $editing === null ? ['quiz/course-prompt.js'] : [],
        ]);
        $response->status = $status;

        return $response;
    }

    /** @return array{id:int,username:string}|null the signed-in site account, looked up once per request */
    private function account(): ?array
    {
        if (!$this->accountLoaded) {
            $this->account = ($this->accountFn)();
            $this->accountLoaded = true;
        }

        return $this->account;
    }

    private function viewerId(): ?int
    {
        return $this->account()['id'] ?? null;
    }

    private function db(): \PDO
    {
        return $this->db ?? Db::module('quiz');
    }

    private function store(): CourseStore
    {
        return $this->store ??= new CourseStore(Db::module('quiz'));
    }

    /** @return array<string,mixed>|null the lesson named by the route's slugs, if the viewer may open it */
    private function findLesson(array $params): ?array
    {
        return $this->store()->lesson((string) ($params['course'] ?? ''), (string) ($params['lesson'] ?? ''), $this->viewerId());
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
