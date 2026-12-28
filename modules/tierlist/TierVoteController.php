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
 * the room code (no sign-in needed) joins, and everyone votes on the tier of
 * the same item at the same time. The owner can go back and reopen one, and can
 * vote too, from the host page. When the owner finishes the vote, the items
 * move to the tiers the group chose. Joining is ShowdownController::join() for both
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

    /** Host controls: {action: start|goto|lock|reopen, position}. Answers with the room's state. */
    public function control(array $params): Response
    {
        $open = $this->ownedOpenRoom($params);
        $id = (int) $open['showdown_id'];
        $body = Request::json();
        $position = is_int($body['position'] ?? null) ? $body['position'] : 0;

        match ($body['action'] ?? null) {
            'start' => (int) $open['voting_started'] === 1 || $this->showdowns->startVoting($id)
                || throw new HttpException(400, 'Wait for at least one person to join before starting.'),
            'goto' => $this->votes->goTo($id, $position),
            'lock' => $this->votes->lock($id, $position),
            'reopen' => $this->votes->reopen($id, $position),
            default => throw new HttpException(400, 'Unknown action'),
        };

        return $this->stateResponse($open);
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
                'voterCount' => $this->votes->voterCount($id),
                'listUrl' => $isOwner ? url($listPath) : null,
            ], [
                'title' => 'Group vote results',
                'styles' => self::STYLES,
                'scripts' => ['tierlist/lightbox.js'],
                'layout' => 'wide',
            ]);
        }

        if ($isOwner) {
            return Response::redirect($listPath . '/vote');   // the owner runs the room, and votes, from the host page
        }

        return View::page('tierlist', 'vote_room', ['room' => $room, 'voter' => $voter, 'items' => $this->showdowns->itemNames($id)], [
            'title' => 'Group vote',
            'styles' => self::STYLES,
            'scripts' => ['tierlist/lightbox.js', 'tierlist/room.js', 'tierlist/vote.js'],
            'layout' => 'wide',
        ]);
    }

    /** One vote on the item the room is on: {file, tier}, where a null tier skips it. Answers with the room's state. */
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

        return $this->stateResponse($room);
    }

    /** Live state for the host page and the voters (polled). Polling is also what keeps a voter in the room. */
    public function status(array $params): Response
    {
        $room = $this->roomOr404($params['code']);
        if ($this->sessionVoter($room) === null && !$this->isOwner($room)) {
            throw new HttpException(404, 'Room not found');   // same answer as a code that doesn't exist
        }

        return $this->stateResponse($room);
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function stateResponse(array $room): Response
    {
        $id = (int) $room['showdown_id'];
        $voterId = $this->sessionVoter($room)['voter_id'] ?? null;
        $now = time();
        if ($voterId !== null) {
            $this->votes->seen($voterId, $now);
        }
        $this->votes->settle($id, $now);

        return Response::json($this->votes->state($id, $voterId, $now));
    }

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
