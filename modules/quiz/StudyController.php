<?php

declare(strict_types=1);

namespace Modules\Quiz;

use Core\Db;
use Core\HttpException;
use Core\Request;
use Core\Response;
use Core\View;
use Modules\Account\Auth;

/** A signed-in reader's bookmarks and notes (decisions.md D31). The reading page itself is Controller::study(). */
final class StudyController
{
    private const PATH = '/quiz/saved';

    /** @var \Closure(): ?array{id:int,username:string} */
    private \Closure $account;

    public function __construct(private ?\PDO $db = null, ?\Closure $account = null)
    {
        $this->account = $account ?? static fn (): ?array => Auth::user();
    }

    /** GET /quiz/saved: the account's bookmarks and notes. */
    public function saved(array $params = []): Response
    {
        $account = ($this->account)();
        if ($account === null) {
            return Response::redirect(Auth::loginUrl(self::PATH));
        }

        return View::page('quiz', 'saved', $this->store()->saved($account['id']), [
            'title' => 'Bookmarks and notes · Infini Quiz',
            'robots' => 'noindex, nofollow',
            'styles' => ['quiz/quiz.css'],
        ]);
    }

    /** POST /quiz/{course}/{lesson}/bookmark (a plain form): `on` is 1 or 0; `from=saved` goes back to that page. */
    public function bookmark(array $params): Response
    {
        $account = ($this->account)();
        $fromSaved = Request::post('from') === 'saved';
        $lesson = $this->lesson($params, $account['id'] ?? null);
        $page = '/quiz/' . $lesson['course'] . '/' . $lesson['lesson'] . '/study';
        if ($account === null) {
            return Response::redirect(Auth::loginUrl($page));
        }
        if (!$this->store()->bookmark($account['id'], $lesson, Request::post('on') === '1')) {
            throw new HttpException(409, 'You have ' . StudyStore::MAX_BOOKMARKS . ' bookmarks, the most allowed. Remove one to add another.');
        }

        return Response::redirect($fromSaved ? self::PATH : $page);
    }

    /**
     * POST /quiz/{course}/{lesson}/note {part, text}: save, or with no text delete, the note on one part.
     * The part must be one of the lesson's headings, or one that already has a note (its heading may have changed since).
     *
     * @param array<string,mixed>|null $body tests pass the JSON body
     */
    public function note(array $params, ?array $body = null): Response
    {
        $account = ($this->account)();
        if ($account === null) {
            throw new HttpException(401, 'You have been signed out. Copy your note, sign in again and then save it.');
        }
        $lesson = $this->lesson($params, $account['id']);
        $body ??= Request::json();
        $part = $body['part'] ?? null;
        $text = $body['text'] ?? null;
        if (!is_string($part) || !is_string($text) || !mb_check_encoding($part . $text, 'UTF-8')) {
            throw new HttpException(422, 'That note could not be read.');
        }
        $text = trim(str_replace(["\r\n", "\r", "\0"], ["\n", "\n", ''], $text));
        if (mb_strlen($text) > StudyStore::MAX_NOTE) {
            throw new HttpException(422, 'That note is too long: at most ' . number_format(StudyStore::MAX_NOTE) . ' characters.');
        }
        $known = $part === '' || in_array($part, LessonText::parts(LessonText::html($lesson['content'])), true)
            || array_key_exists($part, $this->store()->notes($account['id'], $lesson));
        if (!$known) {
            throw new HttpException(409, 'This lesson has changed since you opened it. Copy your note, reload the page and add it again.');
        }
        if (!$this->store()->saveNote($account['id'], $lesson, $part, $text)) {
            throw new HttpException(409, 'You have ' . number_format(StudyStore::MAX_NOTES) . ' notes, the most allowed. Delete one to add another.');
        }

        return Response::json(['text' => $text]);
    }

    /** POST /quiz/saved/notes/{note}/delete */
    public function deleteNote(array $params): Response
    {
        $account = ($this->account)();
        if ($account === null) {
            return Response::redirect(Auth::loginUrl(self::PATH));
        }
        $this->store()->deleteNote($account['id'], (int) ($params['note'] ?? 0));

        return Response::redirect(self::PATH);
    }

    /** @return array<string,mixed> the lesson, when the viewer may read its text */
    private function lesson(array $params, ?int $viewer): array
    {
        $lesson = (new CourseStore($this->db()))->lesson((string) ($params['course'] ?? ''), (string) ($params['lesson'] ?? ''), $viewer);
        if ($lesson === null || !$lesson['readable']) {
            throw new HttpException(404, 'There is no text to read at this address.');
        }

        return $lesson;
    }

    private function db(): \PDO
    {
        return $this->db ??= Db::module('quiz');
    }

    private function store(): StudyStore
    {
        return new StudyStore($this->db());
    }
}
