<?php

declare(strict_types=1);

namespace Modules\Tierlist;

use Core\HttpException;
use Core\Request;
use Core\Response;
use Core\View;
use Modules\Account\Auth;

/**
 * Group vote: the list owner opens a room over the list's items; anyone with
 * the room code (no sign-in needed) joins at any time and votes on the tier of
 * each one at their own pace. When the owner finishes the vote, the items move
 * to the tiers the group chose. Joining is ShowdownController::join() for both
 * kinds of room; see TierVoteStore for how a tier is picked.
 */
final class TierVoteController extends RoomController
{
    private TierVoteStore $votes;

    public function __construct()
    {
        parent::__construct();
        $this->votes = new TierVoteStore();
    }

    // ---------------------------------------------------------------------
    // Host (list owner)
    // ---------------------------------------------------------------------

    public function host(array $params): Response
    {
        $user = $this->currentUser();
        if ($user === null) {
            return Response::redirect(Auth::loginUrl('/tierlist/lists/' . (int) $params['id'] . '/vote'));
        }

        $list = $this->store->ownedList((int) $params['id'], $user['id']);
        $open = $this->showdowns->openForList((int) $list['list_id'], TierVoteStore::KIND);
        if ($open === null) {
            return Response::redirect('/tierlist/lists/' . (int) $list['list_id']);
        }

        return View::page('tierlist', 'vote_host', [
            'list' => $list,
            'code' => $open['room_code'],
            'isVoter' => $this->sessionVoter($open) !== null,
            'items' => $this->showdowns->itemNames((int) $open['showdown_id']),
        ], [
            'title' => 'Group vote',
            'styles' => self::STYLES,
            'scripts' => ['tierlist/qr.js', 'tierlist/lightbox.js', 'tierlist/room.js', 'tierlist/vote.js'],
            'layout' => 'wide',
        ]);
    }

    public function start(array $params): Response
    {
        $user = $this->requireUser();
        $list = $this->store->ownedList((int) $params['id'], $user['id']);
        $this->votes->start((int) $list['list_id'], (Request::json()['scope'] ?? '') !== 'all');

        return Response::json(['success' => true, 'url' => url('/tierlist/lists/' . (int) $list['list_id'] . '/vote')]);
    }

    /** Ends the vote and moves the items to the tiers the group chose. */
    public function finish(array $params): Response
    {
        $open = $this->ownedOpenRoom($params);
        if (!$this->votes->finish((int) $open['showdown_id'])) {
            throw new HttpException(400, 'Nobody has voted yet. Wait for a vote, or cancel.');
        }

        return Response::json(['success' => true, 'url' => url('/tierlist/vote/' . $open['room_code'])]);
    }

    public function cancel(array $params): Response
    {
        $this->showdowns->cancel((int) $this->ownedOpenRoom($params)['showdown_id']);

        return Response::json(['success' => true]);
    }

    // ---------------------------------------------------------------------
    // Voters
    // ---------------------------------------------------------------------

    public function room(array $params): Response
    {
        // Outsiders go to the join form whether or not the code exists (see ShowdownController::room)
        $code = strtoupper($params['code']);
        $room = $this->showdowns->byCode($code);
        $voter = $room === null ? null : $this->sessionVoter($room);
        $isOwner = $room !== null && $this->isOwner($room);
        if ($room === null || ($voter === null && !$isOwner)) {
            return Response::redirect('/tierlist/join?code=' . rawurlencode($code));
        }
        if ($room['kind'] !== TierVoteStore::KIND) {
            return Response::redirect(self::roomPath($room));
        }

        $id = (int) $room['showdown_id'];
        $listPath = '/tierlist/lists/' . (int) $room['list_id'];

        if ($room['status'] === 'closed') {
            return View::page('tierlist', 'vote_results', [
                'room' => $room,
                'tiers' => $this->votes->results($id),
                'voterCount' => count(array_filter($this->votes->progress($id)['voters'], static fn (array $v): bool => $v['answered'] > 0)),
                'listUrl' => $isOwner ? url($listPath) : null,
            ], [
                'title' => 'Group vote results',
                'styles' => self::STYLES,
                'scripts' => ['tierlist/lightbox.js'],
                'layout' => 'wide',
            ]);
        }

        if ($voter === null) {
            return Response::redirect($listPath . '/vote');   // the owner who isn't voting watches from the host page
        }

        $mine = $this->votes->votesBy($voter['voter_id']);

        return View::page('tierlist', 'vote_room', [
            'room' => $room,
            'voter' => $voter,
            'items' => array_map(static fn (string $name): array => [
                'name' => $name,
                'answered' => array_key_exists($name, $mine),
                'tier' => $mine[$name] ?? null,
            ], $this->showdowns->itemNames($id)),
            'hostUrl' => $isOwner ? url($listPath . '/vote') : null,
        ], [
            'title' => 'Group vote',
            'styles' => self::STYLES,
            'scripts' => ['tierlist/lightbox.js', 'tierlist/room.js', 'tierlist/vote.js'],
            'layout' => 'wide',
        ]);
    }

    /** One vote: {file, tier}, where a null tier skips the item. Voting again on an item changes it. */
    public function vote(array $params): Response
    {
        $room = $this->roomOr404($params['code']);
        $voter = $this->sessionVoter($room) ?? throw new HttpException(404, 'Room not found');

        $body = Request::json();
        $file = $body['file'] ?? null;
        $tier = $body['tier'] ?? null;
        if (!is_string($file) || ($tier !== null && !is_string($tier))) {
            throw new HttpException(400, 'file and tier are required');
        }
        $this->votes->vote((int) $room['showdown_id'], $voter['voter_id'], basename($file), $tier);

        return Response::json(['success' => true]);
    }

    /** Live state for the host page and the voters (polled). */
    public function status(array $params): Response
    {
        $room = $this->roomOr404($params['code']);
        if ($this->sessionVoter($room) === null && !$this->isOwner($room)) {
            throw new HttpException(404, 'Room not found');   // same answer as a code that doesn't exist
        }

        return Response::json(['status' => $room['status']] + $this->votes->progress((int) $room['showdown_id']));
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function roomOr404(string $code): array
    {
        $room = $this->showdowns->byCode(strtoupper($code));

        return $room !== null && $room['kind'] === TierVoteStore::KIND ? $room : throw new HttpException(404, 'Room not found');
    }

    private function ownedOpenRoom(array $params): array
    {
        $user = $this->requireUser();
        $list = $this->store->ownedList((int) $params['id'], $user['id']);

        return $this->showdowns->openForList((int) $list['list_id'], TierVoteStore::KIND)
            ?? throw new HttpException(404, 'No group vote is open for this list.');
    }
}
