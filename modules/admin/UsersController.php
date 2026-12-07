<?php

declare(strict_types=1);

namespace Modules\Admin;

use Core\HttpException;
use Core\Response;
use Modules\Account\Store as AccountStore;

/** Site accounts (tier list and quiz sign-ins). Owner only: it shows email addresses. */
final class UsersController
{
    public function index(): Response
    {
        Guard::require('owner');

        $q = is_string($_GET['q'] ?? null) ? mb_substr(trim($_GET['q']), 0, 100) : '';
        $accounts = new AccountStore();

        return AuthController::page('users', 'Site accounts', [
            'users' => $accounts->listUsers($q, 100),
            'total' => $accounts->countUsers(),
            'q' => $q,
            'done' => is_string($_GET['done'] ?? null) ? $_GET['done'] : '',
        ]);
    }

    public function unlock(array $params): Response
    {
        return $this->act($params, 'unlock', 'user.unlocked', static fn (AccountStore $s, int $id) => $s->unlockUser($id));
    }

    public function signOut(array $params): Response
    {
        return $this->act($params, 'signout', 'user.signed-out', static fn (AccountStore $s, int $id) => $s->signOutEverywhere($id));
    }

    private function act(array $params, string $done, string $event, callable $do): Response
    {
        $admin = Guard::require('owner');
        $id = (int) ($params['id'] ?? 0);

        $accounts = new AccountStore();
        $user = $accounts->findUserById($id);
        if ($user === null) {
            throw new HttpException(404);
        }

        $do($accounts, $id);
        Audit::record($event, (int) $admin['admin_id'], (string) $admin['username'], 'site user ' . $user['username']);

        return Response::redirect('/admin/users?done=' . $done);
    }
}
