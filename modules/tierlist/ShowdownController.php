<?php

declare(strict_types=1);

namespace Modules\Tierlist;

use Core\ClientIp;
use Core\HttpException;
use Core\Request;
use Core\Response;
use Core\View;
use Modules\Account\Auth;

/**
 * Final Showdown: the list owner opens a room over the S tier; anyone with
 * the room code (no sign-in needed) joins, ranks the items and submits. When
 * every joined voter has submitted, the showdown closes and the top 3 appear
 * on the list page. See ShowdownStore for the scoring.
 */
final class ShowdownController
{
    private const STYLES = ['tierlist/tierlist.css'];

    private Store $store;
    private ShowdownStore $showdowns;

    public function __construct()
    {
        $this->store = new Store();
        $this->showdowns = new ShowdownStore();
    }

    // ---------------------------------------------------------------------
    // Host (list owner)
    // ---------------------------------------------------------------------

    public function host(array $params): Response
    {
        $user = $this->currentUser();
        if ($user === null) {
            return Response::redirect(Auth::loginUrl('/tierlist/lists/' . (int) $params['id'] . '/showdown'));
        }

        $list = $this->store->ownedList((int) $params['id'], $user['id']);
        $open = $this->showdowns->openForList((int) $list['list_id']);
        if ($open === null) {
            return Response::redirect('/tierlist/lists/' . (int) $list['list_id']);
        }

        $showdown = $this->showdowns->byCode($open['room_code']);

        return View::page('tierlist', 'showdown_host', [
            'list' => $list,
            'code' => $open['room_code'],
            'voting' => (int) $open['voting_started'] === 1,
            'isVoter' => $showdown !== null && $this->sessionVoter($showdown) !== null,
            'items' => $this->showdowns->itemNames((int) $open['showdown_id']),
        ], [
            'title' => 'Final Showdown',
            'styles' => self::STYLES,
            'scripts' => ['tierlist/qr.js', 'tierlist/lightbox.js', 'tierlist/showdown.js'],
            'layout' => 'wide',
        ]);
    }

    public function start(array $params): Response
    {
        $user = $this->requireUser();
        $list = $this->store->ownedList((int) $params['id'], $user['id']);
        $this->showdowns->start((int) $list['list_id']);

        return Response::json(['success' => true, 'url' => url('/tierlist/lists/' . (int) $list['list_id'] . '/showdown')]);
    }

    /** Locks the lobby: nobody else can join, and everyone who has joined can rank. */
    public function startVoting(array $params): Response
    {
        $user = $this->requireUser();
        $list = $this->store->ownedList((int) $params['id'], $user['id']);
        $open = $this->showdowns->openForList((int) $list['list_id']) ?? throw new HttpException(404, 'No showdown is open for this list.');

        if ((int) $open['voting_started'] !== 1 && !$this->showdowns->startVoting((int) $open['showdown_id'])) {
            throw new HttpException(400, 'Wait for at least one person to join before starting voting.');
        }

        return Response::json(['success' => true]);
    }

    /** Ends the showdown now, counting only the rankings submitted so far. */
    public function end(array $params): Response
    {
        $user = $this->requireUser();
        $list = $this->store->ownedList((int) $params['id'], $user['id']);
        $open = $this->showdowns->openForList((int) $list['list_id']);

        if ($open !== null && !$this->showdowns->close((int) $open['showdown_id'])) {
            throw new HttpException(400, 'Nobody has submitted a ranking yet. Wait for a vote, or cancel the showdown.');
        }

        return Response::json(['success' => true]);
    }

    public function cancel(array $params): Response
    {
        $user = $this->requireUser();
        $list = $this->store->ownedList((int) $params['id'], $user['id']);
        $open = $this->showdowns->openForList((int) $list['list_id']);
        if ($open !== null) {
            $this->showdowns->cancel((int) $open['showdown_id']);
        }

        return Response::json(['success' => true]);
    }

    // ---------------------------------------------------------------------
    // Voters
    // ---------------------------------------------------------------------

    public function joinForm(array $params = [], ?string $error = null, string $code = '', string $name = ''): Response
    {
        return View::page('tierlist', 'showdown_join', [
            'error' => $error,
            'code' => $code !== '' ? $code : strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', (string) ($_GET['code'] ?? '')), 0, 6)),
            'name' => $name,
        ], [
            'title' => 'Join a Final Showdown',
            'styles' => self::STYLES,
        ]);
    }

    public function join(): Response
    {
        $code = strtoupper(trim(Request::post('code')));
        $name = trim(Request::post('name'));

        // The room code is the only key to a showdown (and to the list owner's files in it), so
        // every join is throttled per IP; one that works is refunded below.
        $attempt = $this->showdowns->reserveJoin(ClientIp::resolve($_SERVER), time());
        if ($attempt === null) {
            $response = $this->joinForm([], 'Too many attempts. Wait an hour and try again.', $code, $name);
            $response->status = 429;
            return $response;
        }

        $error = null;
        $showdown = preg_match('/^[A-Z0-9]{6}$/', $code) ? $this->showdowns->byCode($code) : null;

        // Someone already in (this browser) just goes back to their room, even after the lobby locks
        if ($showdown !== null && $showdown['status'] === 'open' && $this->sessionVoter($showdown) !== null) {
            $this->showdowns->refundJoin($attempt);
            return Response::redirect('/tierlist/showdown/' . $code);
        }

        if ($showdown === null || $showdown['status'] !== 'open') {
            $error = $showdown === null ? 'No showdown found with that room code.' : 'That showdown has already ended.';
        } elseif ((int) $showdown['voting_started'] === 1) {
            $error = 'Voting has already started, so no one else can join.';
        } elseif (!preg_match('/^.{1,30}$/us', $name)) {
            $error = 'Your name must be between 1 and 30 characters.';
        }

        if ($error !== null) {
            $response = $this->joinForm([], $error, $code, $name);
            $response->status = 422;
            return $response;
        }

        $this->showdowns->refundJoin($attempt);
        $_SESSION['showdown_voters'][$showdown['showdown_id']] = $this->showdowns->addVoter((int) $showdown['showdown_id'], $name);

        return Response::redirect('/tierlist/showdown/' . $code);
    }

    public function room(array $params): Response
    {
        // Outsiders go to the join form whether or not the code exists, so this page can't be
        // used to test codes; the join form is throttled.
        $showdown = $this->showdowns->byCode(strtoupper($params['code']));
        if ($showdown === null) {
            return Response::redirect('/tierlist/join?code=' . rawurlencode(strtoupper($params['code'])));
        }
        $isOwner = $this->isOwner($showdown);
        $voter = $this->sessionVoter($showdown);

        $id = (int) $showdown['showdown_id'];
        $closed = $showdown['status'] === 'closed';

        if ($voter === null && !($isOwner && $closed)) {
            // The owner who isn't voting watches from the host page
            return Response::redirect($isOwner
                ? '/tierlist/lists/' . (int) $showdown['list_id'] . '/showdown'
                : '/tierlist/join?code=' . $showdown['room_code']);
        }

        return View::page('tierlist', 'showdown_room', [
            'showdown' => $showdown,
            'voter' => $voter,
            'closed' => $closed,
            'lobby' => !$closed && (int) $showdown['voting_started'] !== 1,
            'items' => $closed || (int) $showdown['voting_started'] !== 1 ? [] : $this->showdowns->itemNames($id),
            'results' => $closed ? $this->resultSections($id) : null,
            'fileBase' => url('/tierlist/showdown/' . $showdown['room_code'] . '/files'),
        ], [
            'title' => 'Final Showdown',
            'styles' => self::STYLES,
            'scripts' => ['tierlist/lightbox.js', 'tierlist/showdown.js'],
            'layout' => 'wide',
        ]);
    }

    public function rank(array $params): Response
    {
        $showdown = $this->showdownOr404($params['code']);
        $voter = $this->sessionVoter($showdown) ?? throw new HttpException(404, 'Showdown not found');

        $order = Request::json()['order'] ?? null;
        if (!is_array($order)) {
            throw new HttpException(400, 'order is required');
        }
        $order = array_map(static fn ($n): string => basename((string) $n), $order);

        $closed = $this->showdowns->submit((int) $showdown['showdown_id'], $voter['voter_id'], array_values($order));

        return Response::json(['success' => true, 'closed' => $closed]);
    }

    /** Live state for the host page and the voter room (polled). */
    public function status(array $params): Response
    {
        $showdown = $this->showdownOr404($params['code']);
        if ($this->sessionVoter($showdown) === null && !$this->isOwner($showdown)) {
            throw new HttpException(404, 'Showdown not found'); // same answer as a code that doesn't exist
        }

        return Response::json([
            'status' => $showdown['status'],
            'voting' => (int) $showdown['voting_started'] === 1,
            'list_url' => url('/tierlist/lists/' . (int) $showdown['list_id']),
            'voters' => $this->showdowns->voters((int) $showdown['showdown_id']),
        ]);
    }

    /** One of the showdown's items, for the host and for voters (who don't own the files). */
    public function file(array $params): Response
    {
        $showdown = $this->showdownOr404($params['code']);
        if ($this->sessionVoter($showdown) === null && !$this->isOwner($showdown)) {
            throw new HttpException(404, 'File not found');
        }

        $name = basename($params['name']);
        if (!in_array($name, $this->showdowns->itemNames((int) $showdown['showdown_id']), true)) {
            throw new HttpException(404, 'File not found');
        }

        return Controller::mediaResponse((int) $showdown['user_id'], $name);
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function showdownOr404(string $code): array
    {
        return $this->showdowns->byCode(strtoupper($code)) ?? throw new HttpException(404, 'Showdown not found');
    }

    /** The signed-in voter for this showdown in this browser session, if any. */
    private function sessionVoter(array $showdown): ?array
    {
        $voterId = $_SESSION['showdown_voters'][$showdown['showdown_id']] ?? null;

        return is_int($voterId) ? $this->showdowns->voter((int) $showdown['showdown_id'], $voterId) : null;
    }

    private function isOwner(array $showdown): bool
    {
        $user = $this->currentUser();

        return $user !== null && $user['id'] === (int) $showdown['user_id'];
    }

    /** @return array{top: list<array>, others: list<array>} */
    private function resultSections(int $showdownId): array
    {
        $results = $this->showdowns->results($showdownId);

        return ['top' => array_slice($results, 0, 3), 'others' => array_slice($results, 3)];
    }

    /** @return array{id: int, username: string}|null */
    private function currentUser(): ?array
    {
        return Auth::user();
    }

    /** @return array{id: int, username: string} */
    private function requireUser(): array
    {
        return $this->currentUser() ?? throw new HttpException(401, 'Not signed in');
    }
}
