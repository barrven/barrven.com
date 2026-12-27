<?php

declare(strict_types=1);

namespace Modules\Tierlist;

use Core\HttpException;
use Core\Response;
use Modules\Account\Auth;

/**
 * What Final Showdown and group vote rooms share: who is in the room, and
 * serving the room's media to them. Everyone else gets the same 404 as for a
 * code that doesn't exist.
 */
abstract class RoomController
{
    protected const STYLES = ['tierlist/tierlist.css'];

    protected Store $store;
    protected ShowdownStore $showdowns;

    public function __construct()
    {
        $this->store = new Store();
        $this->showdowns = new ShowdownStore();
    }

    /** One of the room's items, for the host and for voters (who don't own the files). */
    public function file(array $params): Response
    {
        [$ownerId, $name] = $this->roomFile($params);

        return Controller::mediaResponse($ownerId, $name);
    }

    /** Its thumbnail. An image that can't have one is sent in full; a video gets a 404. */
    public function thumb(array $params): Response
    {
        [$ownerId, $name] = $this->roomFile($params);
        $thumb = Controller::thumbResponse($ownerId, $name);
        if ($thumb !== null) {
            return $thumb;
        }
        if (Store::isVideo($name)) {
            throw new HttpException(404, 'No thumbnail');
        }

        return Controller::mediaResponse($ownerId, $name);
    }

    /** @return array{0: int, 1: string} owner id and file name, once the visitor is known to be in the room */
    private function roomFile(array $params): array
    {
        $room = $this->showdowns->byCode(strtoupper($params['code']));
        $name = basename($params['name']);
        if ($room === null || ($this->sessionVoter($room) === null && !$this->isOwner($room))
            || !in_array($name, $this->showdowns->itemNames((int) $room['showdown_id']), true)) {
            throw new HttpException(404, 'File not found');
        }

        return [(int) $room['user_id'], $name];
    }

    /** The voter this browser session joined the room as, if any. */
    protected function sessionVoter(array $room): ?array
    {
        $voterId = $_SESSION['showdown_voters'][$room['showdown_id']] ?? null;

        return is_int($voterId) ? $this->showdowns->voter((int) $room['showdown_id'], $voterId) : null;
    }

    protected function isOwner(array $room): bool
    {
        $user = $this->currentUser();

        return $user !== null && $user['id'] === (int) $room['user_id'];
    }

    /** The voters' page of a room, of either kind. */
    protected static function roomPath(array $room): string
    {
        return ($room['kind'] === TierVoteStore::KIND ? '/tierlist/vote/' : '/tierlist/showdown/') . $room['room_code'];
    }

    /** @return array{id: int, username: string}|null */
    protected function currentUser(): ?array
    {
        return Auth::user();
    }

    /** @return array{id: int, username: string} */
    protected function requireUser(): array
    {
        return $this->currentUser() ?? throw new HttpException(401, 'Not signed in');
    }
}
