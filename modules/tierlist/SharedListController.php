<?php

declare(strict_types=1);

namespace Modules\Tierlist;

use Core\HttpException;
use Core\Response;
use Core\Seo;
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

        $results = (new ShowdownStore())->latestResultsForList($listId);
        $base = url('/tierlist/shared/' . $list['share_token']);

        // Chat apps read these when someone posts the link. The picture is the showdown's winner; its
        // address names the item, so a new winner isn't hidden by an app's copy of the old picture.
        $preview = ['preview' => true, 'description' => 'A tier list shared from ' . APP_NAME . '. Open it to see how everything ranked.'];
        if ($results !== null) {
            $preview['description'] = 'See the Final Showdown winners and the full tier list.';
            $preview['image'] = $base . '/preview/' . pathinfo($results['top'][0]['file_name'], PATHINFO_FILENAME) . '.jpg';
            $preview['imageSize'] = Thumbnail::PREVIEW_SIZE;
        }

        return View::page('tierlist', 'shared', [
            'list' => $list,
            'tiers' => $this->store->tierData($listId),
            'results' => $results,
            'base' => $base,
        ], [
            'title' => $list['list_name'],
            'styles' => ['tierlist/tierlist.css'],
            'scripts' => ['tierlist/lightbox.js'],
            'layout' => 'wide',
        ] + $preview);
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

    /** The link preview picture: the showdown winner only. The site icon stands in when none can be made. */
    public function preview(array $params): Response
    {
        $list = $this->sharedList($params);
        $winner = (new ShowdownStore())->latestResultsForList((int) $list['list_id'])['top'][0]['file_name'] ?? '';
        if (pathinfo($winner, PATHINFO_FILENAME) !== $params['item']) {
            throw new HttpException(404, 'File not found');
        }
        $path = Thumbnail::preview((int) $list['user_id'], $winner);

        return $path === null ? Response::redirect(Seo::DEFAULT_IMAGE) : Response::file($path, 'image/jpeg', [
            'Cache-Control' => 'private, max-age=86400',
            'Content-Disposition' => 'inline',
        ]);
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
