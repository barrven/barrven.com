<?php

declare(strict_types=1);

namespace Modules\Tierlist;

use Core\HttpException;
use Core\Response;
use Core\View;
use Modules\Account\Auth;

/**
 * Share links: the owner turns one on for a list, and anyone who has it can view
 * the list as it is now, without signing in. Nothing here can change the list,
 * and the pages never show the owner's name or the files' uploaded names.
 */
final class SharedListController
{
    private Store $store;

    public function __construct()
    {
        $this->store = new Store();
    }

    // ---- Owner ----

    /** Turns sharing on and answers with the link's path. A list that is already shared keeps its link. */
    public function start(array $params): Response
    {
        $user = $this->requireUser();
        $token = $this->store->share((int) $params['id'], $user['id']);
        AuditLog::info('List shared by link: ' . (int) $params['id'] . " by user {$user['id']}");

        return Response::json(['success' => true, 'url' => url('/tierlist/shared/' . $token)]);
    }

    /** Turns sharing off; the old link stops working for good. */
    public function stop(array $params): Response
    {
        $user = $this->requireUser();
        $this->store->unshare((int) $params['id'], $user['id']);
        AuditLog::info('List no longer shared: ' . (int) $params['id'] . " by user {$user['id']}");

        return Response::json(['success' => true]);
    }

    // ---- Anyone with the link ----

    public function view(array $params): Response
    {
        $list = $this->sharedList($params);
        $listId = (int) $list['list_id'];

        return View::page('tierlist', 'shared', [
            'list' => $list,
            'tiers' => $this->store->tierData($listId),
            'results' => (new ShowdownStore())->latestResultsForList($listId),
            'base' => url('/tierlist/shared/' . $list['share_token']),
        ], [
            'title' => $list['list_name'],
            'styles' => ['tierlist/tierlist.css'],
            'scripts' => ['tierlist/lightbox.js'],
            'layout' => 'wide',
        ]);
    }

    public function file(array $params): Response
    {
        [$ownerId, $name] = $this->sharedFile($params);

        return Controller::mediaResponse($ownerId, $name);
    }

    /** The small preview. An image without one is sent in full; a video then shows its own first frame. */
    public function thumb(array $params): Response
    {
        [$ownerId, $name] = $this->sharedFile($params);
        $thumb = Controller::thumbResponse($ownerId, $name);
        if ($thumb === null && Store::isVideo($name)) {
            throw new HttpException(404, 'No thumbnail');
        }

        return $thumb ?? Controller::mediaResponse($ownerId, $name);
    }

    // ---- Helpers ----

    private function sharedList(array $params): array
    {
        return $this->store->sharedList((string) $params['token'])
            ?? throw new HttpException(404, 'This tier list is not shared. The link may have been turned off.');
    }

    /** The owner and name of a file in the shared list itself; the owner's other lists stay private. @return array{int, string} */
    private function sharedFile(array $params): array
    {
        $list = $this->sharedList($params);
        $name = basename((string) $params['name']);
        if (!in_array($name, $this->store->fileNames((int) $list['list_id']), true)) {
            throw new HttpException(404, 'File not found');
        }

        return [(int) $list['user_id'], $name];
    }

    /** @return array{id: int, username: string} */
    private function requireUser(): array
    {
        return Auth::user() ?? throw new HttpException(401, 'Not signed in');
    }
}
