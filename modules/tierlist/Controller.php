<?php

declare(strict_types=1);

namespace Modules\Tierlist;

use Core\HttpException;
use Core\Request;
use Core\Response;
use Core\Upload;
use Core\View;
use Modules\Account\Auth;

/**
 * Tier List Maker: pages (dashboard, list editor), the JSON API the editor
 * talks to, and serving uploaded files to their owner.
 *
 * Sign-in is the shared site account (modules/account, Auth::user()). All
 * list and file access is limited to the signed-in account's own lists.
 */
final class Controller
{
    private const THUMBNAIL_BUDGET_SECONDS = 15;

    private const STYLES = ['tierlist/tierlist.css'];

    private Store $store;

    public function __construct()
    {
        $this->store = new Store();
    }

    // ---------------------------------------------------------------------
    // Pages
    // ---------------------------------------------------------------------

    public function dashboard(): Response
    {
        $user = $this->currentUser();
        if ($user === null) {
            return View::page('tierlist', 'welcome', [], ['title' => 'Tier List Maker', 'styles' => self::STYLES]);
        }

        return View::page('tierlist', 'dashboard', [
            'user' => $user,
            'lists' => $this->store->listsForUser($user['id']),
        ], [
            'title' => 'Tier List Maker',
            'styles' => self::STYLES,
            'scripts' => ['tierlist/upload.js', 'tierlist/dashboard.js'],
            'layout' => 'wide',
        ]);
    }

    public function editor(array $params): Response
    {
        $user = $this->currentUser();
        if ($user === null) {
            return Response::redirect(Auth::loginUrl('/tierlist/lists/' . (int) $params['id']));
        }

        $list = $this->store->ownedList((int) $params['id'], $user['id']);

        // The list is locked while a Final Showdown or group vote runs; send editors to its room
        $room = $this->store->openRoom((int) $list['list_id']);
        if ($room !== null) {
            return Response::redirect($room['path']);
        }

        return View::page('tierlist', 'editor', [
            'user' => $user,
            'list' => $list,
            'results' => (new ShowdownStore())->latestResultsForList((int) $list['list_id']),
            'shareToken' => $this->store->shareToken((int) $list['list_id'], $user['id']),
            'voteCode' => (new TierVoteStore())->latestCodeForList((int) $list['list_id']),
        ], [
            'title' => $list['list_name'],
            'styles' => self::STYLES,
            'scripts' => ['tierlist/upload.js', 'tierlist/editor.js', 'tierlist/share.js', 'tierlist/lightbox.js'],
            'layout' => 'wide',
        ]);
    }

    // ---------------------------------------------------------------------
    // JSON API
    // ---------------------------------------------------------------------

    public function createList(): Response
    {
        $user = $this->requireUser();
        $this->guardUploadSize();

        $name = Request::post('listName');
        // 1-100 characters (not bytes); the mbstring extension isn't installed here
        if (!preg_match('/^.{1,100}$/us', $name)) {
            throw new HttpException(400, 'List name must be between 1 and 100 characters');
        }

        $listId = $this->store->createList($user['id'], $user['username'], $name);
        $this->log("List created: {$listId} '{$this->clean($name)}' by " . $this->who());
        $result = $this->storeUploads($listId, $user['id']);

        return Response::json(['success' => true, 'list_id' => $listId] + $result);
    }

    public function renameList(array $params): Response
    {
        $user = $this->requireUser();

        $name = trim((string) (Request::json()['listName'] ?? ''));
        if (!preg_match('/^.{1,100}$/us', $name)) {
            throw new HttpException(400, 'List name must be between 1 and 100 characters');
        }

        $this->store->renameList((int) $params['id'], $user['id'], $name);
        $this->log("List renamed: {$params['id']} to '{$this->clean($name)}' by " . $this->who());

        return Response::json(['success' => true, 'list_name' => $name]);
    }

    public function deleteList(array $params): Response
    {
        $user = $this->requireUser();
        $this->store->deleteList((int) $params['id'], $user['id']);
        $this->log("List deleted: " . (int) $params['id'] . ' by ' . $this->who());

        return Response::json(['success' => true]);
    }

    public function addFiles(array $params): Response
    {
        $user = $this->requireUser();
        $this->guardUploadSize();

        $list = $this->store->ownedList((int) $params['id'], $user['id']);
        $this->store->assertUnlocked((int) $list['list_id']);
        $result = $this->storeUploads((int) $list['list_id'], $user['id']);

        return Response::json(['success' => true, 'list_id' => (int) $list['list_id']] + $result);
    }

    public function deleteFiles(array $params): Response
    {
        $user = $this->requireUser();
        $fileNames = Request::json()['filenames'] ?? null;

        if (!is_array($fileNames) || $fileNames === []) {
            throw new HttpException(400, 'filenames must be a non-empty array');
        }

        $fileNames = array_map(static fn ($name): string => basename((string) $name), $fileNames);
        $deleted = $this->store->deleteFiles((int) $params['id'], $user['id'], $fileNames);
        $this->log("Files deleted: $deleted of " . count($fileNames) . ' from list ' . (int) $params['id'] . ' by ' . $this->who());

        return Response::json(['success' => true, 'deleted' => $deleted]);
    }

    public function loadTiers(array $params): Response
    {
        $user = $this->requireUser();
        $list = $this->store->ownedList((int) $params['id'], $user['id']);

        // Editors poll this with the revision they last saw (?rev=...); an
        // unchanged list gets a tiny reply instead of the full tier data.
        $rev = $this->store->listRevision((int) $list['list_id']);
        if (($_GET['rev'] ?? null) === $rev) {
            return Response::json(['unchanged' => true]);
        }

        $room = $this->store->openRoom((int) $list['list_id']);

        return Response::json($this->store->tierData((int) $list['list_id'])
            + ['list_name' => $list['list_name'], 'rev' => $rev, 'room_url' => $room === null ? null : url($room['path']),
                'names' => (object) $this->store->originalNames((int) $list['list_id'])]);
    }

    public function listLists(): Response
    {
        $user = $this->requireUser();
        $rev = $this->store->listsRevision($user['id']);
        if (($_GET['rev'] ?? null) === $rev) {
            return Response::json(['unchanged' => true]);
        }

        return Response::json(['rev' => $rev, 'lists' => $this->store->listsForUser($user['id'])]);
    }

    public function saveTiers(array $params): Response
    {
        $user = $this->requireUser();
        $list = $this->store->ownedList((int) $params['id'], $user['id']);

        $tierData = Request::json()['tierData'] ?? null;
        if (!is_array($tierData)) {
            throw new HttpException(400, 'tierData is required');
        }

        // Keep only known tiers, and reduce each entry to a bare file name
        $clean = [];
        foreach ([...Store::TIERS, 'L'] as $tier) {
            $entries = $tierData[$tier] ?? [];
            if (!is_array($entries)) {
                throw new HttpException(400, "Tier $tier must be an array");
            }
            $clean[$tier] = array_map(static fn ($path): string => basename((string) $path), $entries);
        }

        $updated = $this->store->saveTiers((int) $list['list_id'], $clean);

        return Response::json(['success' => true, 'updated' => $updated]);
    }

    public function resetTiers(array $params): Response
    {
        $user = $this->requireUser();
        $list = $this->store->ownedList((int) $params['id'], $user['id']);
        $this->store->resetTiers((int) $list['list_id']);

        return Response::json(['success' => true]);
    }

    // ---------------------------------------------------------------------
    // Uploaded files
    // ---------------------------------------------------------------------

    /** Streams one of the signed-in user's own uploads. */
    public function file(array $params): Response
    {
        $user = $this->currentUser();
        $name = basename($params['name']);

        if ($user === null || !$this->store->userOwnsFile($user['id'], $name)) {
            throw new HttpException(404, 'File not found');
        }

        return self::mediaResponse($user['id'], $name);
    }

    /**
     * Streams the thumbnail of one of the signed-in user's own uploads, making it first if it has none
     * (older uploads). 404 when none can be made; the page then shows the original.
     */
    public function thumb(array $params): Response
    {
        $user = $this->currentUser();
        $name = basename($params['name']);

        if ($user === null || !$this->store->userOwnsFile($user['id'], $name)) {
            throw new HttpException(404, 'File not found');
        }

        return self::thumbResponse($user['id'], $name) ?? throw new HttpException(404, 'No thumbnail');
    }

    /** The thumbnail of an upload in a user's folder (already authorised by the caller), or null when none can be made. */
    public static function thumbResponse(int $ownerId, string $name): ?Response
    {
        $path = Thumbnail::make($ownerId, $name);

        return $path === null ? null : Response::file($path, Thumbnail::mime($path), [
            'Cache-Control' => 'private, max-age=604800',
            'Content-Disposition' => 'inline',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }

    /** Streams an upload from a user's folder (already authorised by the caller). */
    public static function mediaResponse(int $ownerId, string $name): Response
    {
        $path = Store::uploadDir($ownerId) . '/' . basename($name);
        $mime = is_file($path) ? Upload::detectType($path) : null;

        // Only ever serve types a browser renders as plain media
        if ($mime === null || !isset(Upload::MEDIA_TYPES[$mime])) {
            throw new HttpException(404, 'File not found');
        }

        return Response::file($path, $mime, [
            'Cache-Control' => 'private, max-age=86400',
            'Content-Disposition' => 'inline',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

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

    private function log(string $message): void
    {
        AuditLog::info($message);
    }

    private function who(): string
    {
        $user = $this->currentUser();

        return $user !== null ? "'{$this->clean((string) $user['username'])}' (user {$user['id']})" : 'anonymous';
    }

    private function clean(string $value): string
    {
        return AuditLog::clean($value);
    }

    /**
     * When a request is bigger than PHP's post_max_size, PHP silently drops
     * the whole body. Report that instead of "no files".
     */
    private function guardUploadSize(): void
    {
        $length = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
        if ($length > 0 && $_POST === [] && $_FILES === []) {
            $this->log("Upload too large: $length bytes, " . $this->who());
            throw new HttpException(413, 'Upload too large. Try fewer or smaller files.');
        }
    }

    /** @return array{uploaded: list<string>, skipped: list<string>, limit_reached: bool} */
    private function storeUploads(int $listId, int $userId): array
    {
        $uploaded = [];
        $skipped = [];
        $dir = Store::uploadDir($userId);
        $received = 0;
        $count = $this->store->fileCount($listId);
        $limitReached = false;
        // Thumbnails are made as files arrive, but only for a while: past the budget they are made when first asked for
        $thumbsUntil = microtime(true) + self::THUMBNAIL_BUDGET_SECONDS;
        @set_time_limit(120);

        foreach (Upload::normalize($_FILES['filesInput'] ?? null) as $file) {
            if ($file['error'] === UPLOAD_ERR_NO_FILE) {
                continue;
            }

            $received++;
            if ($count >= Store::MAX_FILES_PER_LIST) {
                $limitReached = true;
                $skipped[] = $file['name'];
                continue;
            }
            $stored = Upload::store($file, $dir);
            if ($stored === null) {
                $skipped[] = $file['name'];
                $this->log("Upload rejected: '{$this->clean((string) $file['name'])}' (error {$file['error']}) for list $listId, " . $this->who());
                continue;
            }

            $this->store->addFile($listId, $stored, Store::cleanOriginalName((string) $file['name']));
            if (microtime(true) < $thumbsUntil) {
                Thumbnail::make($userId, $stored);
            }
            $uploaded[] = $stored;
            $count++;
            $this->log("Upload stored: '{$this->clean((string) $file['name'])}' as $stored ({$file['size']} bytes) in list $listId, " . $this->who());
        }

        if ($received > 0) {
            $this->log(sprintf('Upload batch for list %d: %d stored, %d rejected, %s', $listId, count($uploaded), count($skipped), $this->who()));
        }

        if ($limitReached) {
            $this->log("List $listId is full (" . Store::MAX_FILES_PER_LIST . ' files); extra uploads skipped, ' . $this->who());
        }

        return ['uploaded' => $uploaded, 'skipped' => $skipped, 'limit_reached' => $limitReached];
    }
}
