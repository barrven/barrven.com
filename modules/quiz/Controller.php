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
    private const NOT_SERVED = 'That question is no longer open. Load a new one and try again.';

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
     * the database behind `$store`, for creating courses and saving questions.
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

        $viewer = $this->viewerId();

        return View::page('quiz', 'course', [
            'course' => $course,
            'shareUrl' => Request::baseUrl() . '/quiz/' . $course['slug'],
            'saved' => $viewer === null || !$course['readable'] ? null : (new StudyStore($this->db()))->inCourse($viewer, $course['slug']),
        ], [
            'title' => $course['title'] . ' · Infini Quiz',
            'description' => $course['description'] !== '' ? $course['description'] : 'Practice questions for ' . $course['title'] . ', on Infini Quiz.',
            // Only the built-in courses are worth a search result; a visitor's own course is theirs (or shared by link).
            'robots' => $course['builtin'] ? null : 'noindex, nofollow',
            'styles' => ['quiz/quiz.css'],
            'scripts' => ['quiz/stats.js', 'quiz/stats-panel.js', 'quiz/progress.js'],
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
            'loginUrl' => $this->account() === null ? Auth::loginUrl('/quiz/' . $lesson['course'] . '/' . $lesson['lesson']) : null,
        ], [
            'title' => $lesson['title'] . ' · Infini Quiz',
            // A generated-question page with little text of its own; the course page is the one to find.
            'robots' => 'noindex, follow',
            'styles' => ['quiz/quiz.css'],
            'scripts' => ['quiz/stats.js', 'quiz/quiz.js'],
        ]);
    }

    /**
     * GET /quiz/{course}/{lesson}/study: the lesson's text to read (D28). A quiz-only
     * course answers the same 404 as a missing one.
     */
    public function study(array $params): Response
    {
        $lesson = $this->findLesson($params);
        $course = $lesson === null ? null : $this->store()->course($lesson['course'], $this->viewerId());
        if ($lesson === null || $course === null || !$lesson['readable']) {
            throw new HttpException(404, 'There is no text to read at this address.');
        }

        $lessons = array_merge(...array_column($course['sections'], 'lessons'));
        $at = (int) array_search($lesson['lesson'], array_column($lessons, 'slug'), true);

        $html = LessonText::html($lesson['content'], $lesson['course'], (new CourseImages($this->db()))->forCourse($lesson['course']), $course['owned']);
        $viewer = $this->viewerId();
        $saved = new StudyStore($this->db());

        return View::page('quiz', 'study', [
            'lesson' => $lesson,
            'html' => $viewer === null ? $html : LessonText::withNotes($html, $saved->notes($viewer, $lesson)),
            'bookmarked' => $viewer === null ? null : $saved->isBookmarked($viewer, $lesson),
            'previous' => $lessons[$at - 1] ?? null,
            'next' => $lessons[$at + 1] ?? null,
            'total' => count($lessons),
        ], [
            'title' => 'Read: ' . $lesson['title'] . ' · Infini Quiz',
            // Visitors write these pages, links included.
            'robots' => 'noindex, nofollow',
            'styles' => ['blog/blog.css', 'quiz/quiz.css'],   // blog.css styles rendered Markdown (.prose)
            'scripts' => $viewer === null ? ['quiz/progress.js'] : ['quiz/progress.js', 'quiz/notes.js'],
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
            // The question bank (D27) must never cost a visitor their question.
            try {
                $payload['id'] = $this->questions()->save($lesson, $payload, time());
                Served::add($_SESSION, $payload['id']);
            } catch (\Throwable $e) {
                Log::error('Question not saved: ' . $e->getMessage(), 'quiz');
            }
        }

        return Response::json($payload, $status);
    }

    /**
     * POST /quiz/{course}/{lesson}/rating  body {"id": 12, "question": "...", "rating": "up" | "down" | null, "stats": true}
     * Stores a thumbs up or down, or its removal (null), with the saved question
     * (D27) and reports it to the visitor stats (modules/analytics). Counted only
     * for a question that this session was actually served for this lesson, so
     * nobody can post made-up questions. The visitor stats skip a signed-in admin
     * and a browser that opted out ("stats": false); the question bank keeps
     * their ratings. Both skip bots.
     * Always 204: the page reads nothing back, and a refusal tells a spammer nothing.
     *
     * @param array<mixed>|null $body the decoded request body (tests pass it; otherwise read from the request)
     */
    public function rating(array $params, ?array $body = null): Response
    {
        try {
            $body ??= json_decode((string) file_get_contents('php://input'), true);
            $body = is_array($body) ? $body : [];
            $this->storeVote($params, $body, 'rating');
            if (($body['stats'] ?? true) !== false) {
                $this->recordRating($params, $body, time());
            }
        } catch (\Throwable $e) {
            Log::error('Rating not recorded: ' . $e->getMessage(), 'quiz');
        }

        return new Response('', 204, ['Cache-Control' => 'no-store']);
    }

    /**
     * POST /quiz/{course}/{lesson}/flag  body {"id": 12, "flagged": true | false}
     * Stores "flag for review" with the saved question. Always 204, like rating().
     *
     * @param array<mixed>|null $body as for rating()
     */
    public function flag(array $params, ?array $body = null): Response
    {
        try {
            $body ??= json_decode((string) file_get_contents('php://input'), true);
            $this->storeVote($params, is_array($body) ? $body : [], 'flagged');
        } catch (\Throwable $e) {
            Log::error('Flag not recorded: ' . $e->getMessage(), 'quiz');
        }

        return new Response('', 204, ['Cache-Control' => 'no-store']);
    }

    /**
     * @param array<mixed> $body
     * @param 'rating'|'flagged' $field
     */
    private function storeVote(array $params, array $body, string $field): void
    {
        $value = $body[$field] ?? null;
        $valid = array_key_exists($field, $body)
            && ($field === 'rating' ? in_array($value, [...QuestionStore::RATINGS, null], true) : is_bool($value));
        if (!$valid || !is_int($body['id'] ?? null) || UserAgent::isBot((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''))) {
            return;
        }
        $question = $this->servedQuestion(['question' => $body['id']] + $params);
        if ($question === null) {
            return;
        }
        $voter = Served::voter($_SESSION);
        $field === 'rating'
            ? $this->questions()->rate($question['id'], $voter, $value, time())
            : $this->questions()->flag($question['id'], $voter, $value, time());
    }

    /**
     * POST /quiz/{course}/{lesson}/questions/{question}/compare
     * Has the model compare the saved question's meaning with older ones
     * (QuestionLinker). The page calls it once the question is on screen, so
     * nobody waits for it. Always 204.
     */
    public function compare(array $params): Response
    {
        try {
            $llm = getenv('QUIZ_MODE') === 'test' || $this->servedQuestion($params) === null ? null : $this->client();
            if ($llm !== null) {
                ignore_user_abort(true);
                // The session file is locked while open: holding it would make "Next" wait for the model.
                if (session_status() === PHP_SESSION_ACTIVE) {
                    session_write_close();
                }
                (new QuestionLinker($this->questions(), $llm))->compare((int) $params['question'], time());
            }
        } catch (\Throwable $e) {
            Log::error('Question not compared: ' . $e->getMessage(), 'quiz');
        }

        return new Response('', 204, ['Cache-Control' => 'no-store']);
    }

    /** GET /quiz/{course}/{lesson}/questions/{question}/comments: comments on the question and its rewordings. */
    public function comments(array $params): Response
    {
        return $this->commentList($this->servedQuestion($params) ?? throw new HttpException(404, self::NOT_SERVED));
    }

    /**
     * POST /quiz/{course}/{lesson}/questions/{question}/comments  body {"text": "..."}
     * Needs a site account. Answers with the new list.
     *
     * @param array<mixed>|null $body as for rating()
     */
    public function addComment(array $params, ?array $body = null): Response
    {
        $account = $this->account() ?? throw new HttpException(401, 'Log in to leave a comment.');
        $question = $this->servedQuestion($params) ?? throw new HttpException(404, self::NOT_SERVED);
        $body ??= json_decode((string) file_get_contents('php://input'), true);
        $text = is_array($body) && is_string($body['text'] ?? null) ? $body['text'] : '';
        $error = $this->questions()->comment($question['id'], $account['id'], $account['username'], $text, time());

        return $error === null ? $this->commentList($question) : Response::json(['error' => $error], 422);
    }

    /** POST /quiz/{course}/{lesson}/questions/{question}/comments/{comment}/delete: the author deletes a comment. */
    public function deleteComment(array $params): Response
    {
        $account = $this->account() ?? throw new HttpException(401, 'Log in to delete your comment.');
        $question = $this->servedQuestion($params) ?? throw new HttpException(404, self::NOT_SERVED);
        if (!$this->questions()->deleteComment((int) ($params['comment'] ?? 0), $account['id'])) {
            throw new HttpException(404, 'That comment does not exist.');
        }

        return $this->commentList($question);
    }

    /** @param array<string,mixed> $question */
    private function commentList(array $question): Response
    {
        $viewer = $this->viewerId();
        $comments = $this->questions()->comments($this->questions()->group($question['id']));

        return Response::json(['comments' => array_map(static fn (array $c): array => [
            'id' => $c['id'],
            'author' => $c['username'],
            'text' => $c['body'],
            'date' => date('M j, Y', $c['created_at']),
            'mine' => $c['user_id'] === $viewer,
            'reworded' => $c['question_id'] !== $question['id'],   // left on another wording of this question
        ], $comments)])->withHeader('Cache-Control', 'no-store');
    }

    /**
     * The saved question named by the route, if this session was served it, the
     * viewer may still open its lesson, and it belongs there.
     *
     * @return array<string,mixed>|null
     */
    private function servedQuestion(array $params): ?array
    {
        $id = (int) ($params['question'] ?? 0);
        $lesson = Served::has($_SESSION, $id) ? $this->findLesson($params) : null;
        $question = $lesson === null ? null : $this->questions()->find($id);

        return $question !== null && $question['course'] === $lesson['course'] && $question['lesson'] === $lesson['lesson'] ? $question : null;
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
        ] : null, 'images' => $editing === null ? [] : array_map(
            static fn (array $i): array => CourseImages::forPage($i, $editing),
            array_values((new CourseImages($this->db()))->forCourse($editing)),
        )], [
            'title' => ($editing === null ? 'New course' : 'Edit course') . ' · Infini Quiz',
            'robots' => 'noindex, nofollow',
            'styles' => ['quiz/quiz.css'],
            'scripts' => $editing === null ? ['quiz/course-prompt.js'] : ['quiz/lesson-images.js'],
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

    private function questions(): QuestionStore
    {
        return new QuestionStore($this->db());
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
