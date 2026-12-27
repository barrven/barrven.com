<?php

declare(strict_types=1);

namespace Modules\Admin;

use Core\Db;
use Core\HttpException;
use Core\Request;
use Core\Response;
use Modules\Quiz\QuestionStore;

/**
 * The quiz's saved questions with their ratings, flags, comments and similar
 * questions (Modules\Quiz\QuestionStore). Owner only: they include questions
 * from private courses.
 */
final class QuestionsController
{
    private const PER_PAGE = 50;

    public function index(): Response
    {
        Guard::require('owner');

        $filter = [
            'show' => array_key_exists(Request::query('show'), QuestionStore::SHOW) ? Request::query('show') : 'rated',
            'sort' => array_key_exists(Request::query('sort'), QuestionStore::SORT) ? Request::query('sort') : 'votes',
            'course' => mb_substr(Request::query('course'), 0, 80),
            'q' => mb_substr(Request::query('q'), 0, 100),
        ];
        $page = max(1, min(100000, (int) Request::query('page')));
        $store = self::store();
        $list = $store->list($filter, self::PER_PAGE, ($page - 1) * self::PER_PAGE);

        return AuthController::page('questions', 'Quiz questions', $list + [
            'totals' => $store->totals(),
            'courses' => $store->courses(),
            'filter' => $filter,
            'page' => $page,
            'pages' => max(1, (int) ceil($list['matches'] / self::PER_PAGE)),
        ]);
    }

    public function show(array $params): Response
    {
        Guard::require('owner');

        $store = self::store();
        $question = $store->find((int) ($params['id'] ?? 0)) ?? throw new HttpException(404);
        $group = $store->group($question['id']);

        return AuthController::page('question-show', 'Quiz question #' . $question['id'], [
            'question' => $question,
            'votes' => $store->votes([$question['id']]),
            'groupVotes' => count($group) > 1 ? $store->votes($group) : null,
            'neighbours' => $store->neighbours($question['id']),
            'comments' => $store->comments([$question['id']]),
            'done' => Request::query('done'),
        ]);
    }

    public function deleteComment(array $params): Response
    {
        $admin = Guard::require('owner');
        $id = (int) ($params['id'] ?? 0);
        $comment = (int) ($params['comment'] ?? 0);

        if (!self::store()->deleteComment($comment, null)) {
            throw new HttpException(404);
        }
        Audit::record('quiz.comment-deleted', (int) $admin['admin_id'], (string) $admin['username'], 'comment #' . $comment . ' on question #' . $id);

        return Response::redirect('/admin/questions/' . $id . '?done=deleted');
    }

    private static function store(): QuestionStore
    {
        return new QuestionStore(Db::module('quiz'));
    }
}
