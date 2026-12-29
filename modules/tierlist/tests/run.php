<?php

declare(strict_types=1);

/**
 * Dependency-free test runner:  php modules/tierlist/tests/run.php
 * Exits non-zero if any check fails. Uses an in-memory database, never storage/db.
 */

require dirname(__DIR__, 3) . '/src/bootstrap.php';

use Core\ClientIp;
use Modules\Tierlist\AuditLog;
use Modules\Tierlist\ShowdownStore;
use Modules\Tierlist\Store;
use Modules\Tierlist\Thumbnail;
use Modules\Tierlist\TierVoteStore;

$passed = 0;
$failed = 0;

function check(string $name, bool $ok): void
{
    global $passed, $failed;
    if ($ok) {
        $passed++;
        echo "  ok   $name\n";
    } else {
        $failed++;
        echo "  FAIL $name\n";
    }
}

// A Store on an in-memory database with every migration applied.
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec('PRAGMA foreign_keys = ON');
$files = glob(MODULES_ROOT . '/tierlist/migrations/*.sql') ?: [];
sort($files, SORT_NATURAL);
foreach ($files as $file) {
    $pdo->exec((string) file_get_contents($file));
}
$reflection = new ReflectionClass(Store::class);
$store = $reflection->newInstanceWithoutConstructor();
$reflection->getProperty('db')->setValue($store, $pdo);

echo "Legacy password-less rows\n";
// Accounts live in account.sqlite now. This database's users table only holds a member row
// per account for lists.user_id, plus old rows that bin/delete-legacy-users.php removes.
$pdo->exec("INSERT INTO users (user_id, username, home_directory, email, password_hash) VALUES (1, 'sam', '', 'sam@example.com', 'hash')");
$pdo->exec("INSERT INTO users (user_id, username, home_directory) VALUES (2, 'oldtimer', '')");
$pdo->prepare('INSERT INTO lists (user_id, list_name) VALUES (?, ?)')->execute([2, 'old list']);
check('passwordlessUsers lists only rows with no password', array_column($store->passwordlessUsers(), 'username') === ['oldtimer']);
check('deletePasswordless refuses a row that has a password', !$store->deletePasswordless(1));
check('that row is still there', (int) $pdo->query('SELECT COUNT(*) FROM users WHERE user_id = 1')->fetchColumn() === 1);
check('deletePasswordless removes the legacy row', $store->deletePasswordless(2));
check('the legacy row is gone', (int) $pdo->query('SELECT COUNT(*) FROM users WHERE user_id = 2')->fetchColumn() === 0);
check('its lists were removed with it', (int) $pdo->query('SELECT COUNT(*) FROM lists WHERE user_id = 2')->fetchColumn() === 0);

echo "Lists for an account that has no member row yet\n";
$listId = $store->createList(77, 'newbie', 'first list');
check('createList adds the member row and the list', $store->ownedList($listId, 77)['list_name'] === 'first list');
$second = $store->createList(77, 'newbie', 'second list');
check('a second list reuses the member row', $second !== $listId && count($store->listsForUser(77)) === 2);

echo "Uploaded file names\n";
$store->addFile($listId, 'abc123.jpg', 'IMG_0001 (holiday).jpg');
$store->addFile($listId, 'def456.png');
$store->addFile($second, 'zzz.png', 'other list.png');
check('the uploaded name is kept for its stored file, and a file without one has none',
    $store->originalNames($listId) === ['abc123.jpg' => 'IMG_0001 (holiday).jpg']);
check('names are per list', $store->originalNames($second) === ['zzz.png' => 'other list.png']);
check('a name is shown as text only: no path, no control characters, at most 255 characters',
    Store::cleanOriginalName("C:\x5cUsers\x5cme\x5cpic one.png") === 'pic one.png'
    && Store::cleanOriginalName('../../etc/evil.jpg') === 'evil.jpg'
    && Store::cleanOriginalName("a\nb\x00.png") === 'a b .png'
    && Store::cleanOriginalName('   ') === ''
    && mb_strlen(Store::cleanOriginalName(str_repeat('é', 400) . '.jpg')) === 255);
check('tier data and deleting files still work with names', array_sum(array_map('count', $store->tierData($listId))) === 2
    && $store->deleteFiles($listId, 77, ['abc123.jpg']) === 1 && $store->originalNames($listId) === []);

echo "Files per list\n";
$fullList = $store->createList(77, 'newbie', 'big list');
check('a new list has no files and the limit is 500', $store->fileCount($fullList) === 0 && Store::MAX_FILES_PER_LIST === 500);
for ($n = 1; $n <= 3; $n++) {
    $store->addFile($fullList, str_pad((string) $n, 32, '0', STR_PAD_LEFT) . '.jpg');
}
check('fileCount counts that list\'s files only', $store->fileCount($fullList) === 3 && $store->fileCount($second) === 1);

check('allFiles lists every file with its owner, for the thumbnail backfill',
    in_array(['user_id' => 77, 'file_name' => str_pad('1', 32, '0', STR_PAD_LEFT) . '.jpg'], $store->allFiles(), true)
    && count($store->allFiles()) >= 3);

echo "Thumbnails\n";
$thumbUser = 999991;   // a made-up account: its files live in a folder of their own, removed at the end
$thumbDir = Store::uploadDir($thumbUser);
@mkdir($thumbDir, 0777, true);
if (!Thumbnail::canMakeImages()) {
    echo "  skip (no GD in this PHP: enable the gd extension to run the image thumbnail checks)\n";
} else {
    $big = imagecreatetruecolor(1000, 500);
    imagealphablending($big, false);
    imagesavealpha($big, true);
    imagefill($big, 0, 0, (int) imagecolorallocatealpha($big, 200, 30, 30, 64));
    imagepng($big, "$thumbDir/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.png");
    imagejpeg($big, "$thumbDir/bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb.jpg");
    $preview = Thumbnail::preview($thumbUser, 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.png');
    check('a link preview is a 1200x630 JPEG', $preview !== null && array_slice((array) getimagesize($preview), 0, 3) === [1200, 630, IMAGETYPE_JPEG]);
    Thumbnail::delete($thumbUser, 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.png');
    check('deleting a file removes its link preview', $preview !== null && !is_file($preview));
    $small = imagecreatetruecolor(100, 50);
    imagegif($small, "$thumbDir/cccccccccccccccccccccccccccccccc.gif");
    file_put_contents("$thumbDir/dddddddddddddddddddddddddddddddd.jpg", 'this is not an image');
    file_put_contents("$thumbDir/eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee.png", "\x89PNG\r\n\x1a\n" . str_repeat('x', 40));

    check('no thumbnail exists until one is made', Thumbnail::find($thumbUser, 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.png') === null);
    $path = Thumbnail::make($thumbUser, 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.png');
    $size = $path === null ? false : getimagesize($path);
    check('a PNG gets a thumbnail inside the user\'s thumbs folder, longest side 360, same shape',
        $path !== null && str_starts_with($path, "$thumbDir/thumbs/") && $size !== false && $size[0] === 360 && $size[1] === 180);
    check('the thumbnail is found afterwards, and is served as an image type it really is',
        Thumbnail::find($thumbUser, 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.png') === $path
        && in_array(Thumbnail::mime((string) $path), ['image/webp', 'image/jpeg'], true)
        && (new finfo(FILEINFO_MIME_TYPE))->file((string) $path) === Thumbnail::mime((string) $path));
    check('making it again reuses it', Thumbnail::make($thumbUser, 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.png') === $path);
    $jpg = Thumbnail::make($thumbUser, 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb.jpg');
    check('a JPEG gets one too', $jpg !== null && (getimagesize($jpg)[0] ?? 0) === 360);
    $tiny = Thumbnail::make($thumbUser, 'cccccccccccccccccccccccccccccccc.gif');
    check('a small image is not enlarged', $tiny !== null && (getimagesize($tiny)[0] ?? 0) === 100);
    check('a file that is not really an image, or is a broken one, gets none and nothing throws',
        Thumbnail::make($thumbUser, 'dddddddddddddddddddddddddddddddd.jpg') === null
        && Thumbnail::make($thumbUser, 'eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee.png') === null);
    check('a missing file or a path trick gets none', Thumbnail::make($thumbUser, 'ffffffffffffffffffffffffffffffff.png') === null
        && Thumbnail::make($thumbUser, '../../../etc/passwd') === null);
    Thumbnail::delete($thumbUser, 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.png');
    check('delete removes the thumbnail', Thumbnail::find($thumbUser, 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.png') === null);

    // Deleting a file through the store takes its thumbnail with it
    $list = $store->createList($thumbUser, 'thumbuser', 'thumb list');
    $store->addFile($list, 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb.jpg');
    $store->deleteFiles($list, $thumbUser, ['bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb.jpg']);
    check('deleting a file through the store takes its file and its thumbnail',
        Thumbnail::find($thumbUser, 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb.jpg') === null && !is_file("$thumbDir/bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb.jpg"));
}
check('a video gets a thumbnail only when ffmpeg is installed', Thumbnail::ffmpeg() !== null || Thumbnail::make($thumbUser, 'ffffffffffffffffffffffffffffffff.mp4') === null);
foreach (glob("$thumbDir/{,thumbs/}*", GLOB_BRACE) ?: [] as $leftover) {
    is_file($leftover) && unlink($leftover);
}
@rmdir("$thumbDir/thumbs");
@rmdir($thumbDir);

echo "Client IP\n";
check('a spoofed CF header from a non-Cloudflare address is ignored',
    ClientIp::resolve(['REMOTE_ADDR' => '203.0.113.9', 'HTTP_CF_CONNECTING_IP' => '198.51.100.7']) === '203.0.113.9');
check('the CF header is believed from a Cloudflare address',
    ClientIp::resolve(['REMOTE_ADDR' => '172.67.10.10', 'HTTP_CF_CONNECTING_IP' => '198.51.100.7']) === '198.51.100.7');
check('audit log lines cannot be forged with newlines', !str_contains(AuditLog::clean("a\nb"), "\n"));

echo "Showdown join throttle\n";
$showdowns = new ShowdownStore($pdo);
$t = 5_000_000;
$ids = [];
for ($i = 0; $i < ShowdownStore::JOIN_ATTEMPTS_PER_HOUR; $i++) {
    $ids[] = $showdowns->reserveJoin('203.0.113.9', $t + $i);
}
check('joins are allowed up to the hourly limit', !in_array(null, $ids, true));
check('the next failed join is refused', $showdowns->reserveJoin('203.0.113.9', $t + 100) === null);
check('another IP is not affected', $showdowns->reserveJoin('198.51.100.1', $t + 100) !== null);
$showdowns->refundJoin((int) $ids[0]);
check('a join that worked is refunded', $showdowns->reserveJoin('203.0.113.9', $t + 101) !== null);
check('attempts age out after an hour', $showdowns->reserveJoin('203.0.113.9', $t + ShowdownStore::JOIN_WINDOW + 50) !== null);
check('only a hash of the IP is stored', !str_contains(json_encode($pdo->query('SELECT client FROM showdown_join_attempts')->fetchAll()), '203.0.113.9'));
for ($i = 0; $i < ShowdownStore::JOIN_ATTEMPTS_PER_HOUR; $i++) {
    $showdowns->reserveJoin("2001:db8:1:2::$i", $t);
}
check('an IPv6 block counts as one client', $showdowns->reserveJoin('2001:db8:1:2:ffff::1', $t) === null
    && $showdowns->reserveJoin('2001:db8:1:3::1', $t) !== null);
$src = (string) file_get_contents(dirname(__DIR__) . '/ShowdownController.php');
check('non-members get the same 404 as an unknown code', !str_contains($src, 'HttpException(403'));

echo "Group vote\n";
/** The status an HttpException carries, or null when nothing is thrown. */
function statusOf(callable $fn): ?int
{
    try {
        $fn();
        return null;
    } catch (Core\HttpException $e) {
        return $e->status;
    }
}

check('most votes wins', TierVoteStore::winner(['S' => 1, 'B' => 3, 'D' => 2]) === 'B');
check('a tie goes to the tied tier nearest the average', TierVoteStore::winner(['S' => 2, 'C' => 2, 'D' => 1]) === 'C');
check('an even split goes to the higher tier', TierVoteStore::winner(['S' => 1, 'D' => 1]) === 'S' && TierVoteStore::winner(['A' => 2, 'B' => 2]) === 'A');

$votes = new TierVoteStore($pdo);
$voteList = $store->createList(77, 'newbie', 'vote list');
check('an empty list cannot open a vote', statusOf(fn () => $votes->start($voteList, false)) === 400);
foreach (['v1.jpg', 'v2.jpg', 'v3.jpg', 'ranked.jpg'] as $f) {
    $store->addFile($voteList, $f);
}
$store->saveTiers($voteList, ['D' => ['ranked.jpg']]);
$room = $votes->start($voteList, true);
$roomId = (int) $room['showdown_id'];
check('room codes are four digits', preg_match('/^\d{4}$/D', $room['room_code']) === 1);
check('a vote on unranked items leaves the ranked ones out', $showdowns->itemNames($roomId) === ['v1.jpg', 'v2.jpg', 'v3.jpg']);
check('starting again returns the open room', $votes->start($voteList, false)['room_code'] === $room['room_code']);
check('the list is locked while the vote is open', statusOf(fn () => $store->saveTiers($voteList, ['S' => ['v1.jpg']])) === 409
    && $store->openRoom($voteList)['path'] === "/tierlist/lists/$voteList/vote");
check('a Final Showdown cannot start over an open vote', statusOf(fn () => $showdowns->start($voteList)) === 409);
check('an open vote is not a Final Showdown', $showdowns->openForList($voteList) === null);
check('a vote with no votes cannot finish, and stays open', !$votes->finish($roomId) && $store->openRoom($voteList) !== null);

$now = 10_000_000;
$gone = $now + TierVoteStore::PRESENT_SECONDS + 1;
/** The room as [current item, whether it is locked, outcomes]. */
$at = static function (int $time) use ($votes, $roomId): array {
    $state = $votes->state($roomId, null, $time);
    return [$state['item']['name'], $state['item']['locked'], $state['outcomes']];
};
check('voting cannot start in an empty room', !$showdowns->startVoting($roomId));
$ann = $votes->addVoter($roomId, 'Ann', $now);
check('no votes before the host starts', statusOf(fn () => $votes->vote($roomId, $ann, 'v1.jpg', 'S')) === 409);
$showdowns->startVoting($roomId);
$bob = $votes->addVoter($roomId, 'Bob', $now);
check('people can join after voting has begun', $bob > $ann);

$votes->vote($roomId, $ann, 'v1.jpg', 'A');
$votes->vote($roomId, $ann, 'v1.jpg', 'S');
$votes->settle($roomId, $now);
check('the room waits until everyone has voted', $at($now) === ['v1.jpg', false, [null, null, null]]);
$state = $votes->state($roomId, $ann, $now);
check('state shows who is here, who has voted and how many are left, but not the votes', $state['waiting'] === 1 && $state['item']['votes'] === null
    && $state['mine'] === ['voted' => true, 'tier' => 'S']
    && $state['voters'] === [['name' => 'Ann', 'present' => true, 'voted' => true], ['name' => 'Bob', 'present' => true, 'voted' => false]]);
check('only the item on show can be voted on', statusOf(fn () => $votes->vote($roomId, $ann, 'v2.jpg', 'S')) === 409);
check('an unknown tier is refused', statusOf(fn () => $votes->vote($roomId, $ann, 'v1.jpg', 'Z')) === 400);
check('an item outside the room is refused', statusOf(fn () => $votes->vote($roomId, $ann, 'ranked.jpg', 'S')) === 409);
$votes->vote($roomId, $bob, 'v1.jpg', 'S');
$votes->settle($roomId, $now);
$votes->settle($roomId, $now);
check('the last vote locks the item and moves on by exactly one', $at($now) === ['v2.jpg', false, ['S', null, null]]);

$votes->goTo($roomId, 1);
check('the host can go back, and the item shows its votes', $at($now) === ['v1.jpg', true, ['S', null, null]]
    && (array) $votes->state($roomId, null, $now)['item']['votes'] === ['S' => 2]);
check('a locked item takes no votes', statusOf(fn () => $votes->vote($roomId, $ann, 'v1.jpg', 'D')) === 409);
$votes->settle($roomId, $now);
check('the room stays on a locked item', $at($now)[0] === 'v1.jpg');
$votes->goTo($roomId, 99);
check('there is nothing past the last item', $at($now)[0] === 'v1.jpg');
$votes->reopen($roomId, 1);
$votes->settle($roomId, $now);
check('reopening clears that item\'s votes and stays there', $at($now) === ['v1.jpg', false, [null, null, null]] && $votes->state($roomId, null, $now)['waiting'] === 2);
$votes->vote($roomId, $ann, 'v1.jpg', 'B');
$votes->vote($roomId, $bob, 'v1.jpg', 'B');
$votes->settle($roomId, $now);
check('everyone voting again locks it again', $at($now) === ['v2.jpg', false, ['B', null, null]]);

$votes->vote($roomId, $ann, 'v2.jpg', 'C');
$votes->settle($roomId, $now);
$votes->seen($ann, $gone);
$votes->settle($roomId, $gone);
check('someone who left is not waited for', $at($gone) === ['v3.jpg', false, ['B', 'C', null]]
    && array_column($votes->state($roomId, null, $gone)['voters'], 'present') === [true, false]);
$votes->settle($roomId, $gone + 100);
check('an empty room does not move on by itself', $at($gone + 100)[0] === 'v3.jpg');
$votes->lock($roomId, 3);
$votes->lock($roomId, 3);
check('the host can lock an item early, and the last one stays on show', $at($gone) === ['v3.jpg', true, ['B', 'C', '']]);

$otherList = $store->createList(77, 'newbie', 'other vote');
$store->addFile($otherList, 'v1.jpg');
$otherRoom = (int) $votes->start($otherList, true)['showdown_id'];
$votes->addVoter($otherRoom, 'Eve', $now);
$showdowns->startVoting($otherRoom);
check('a voter from another room is refused', statusOf(fn () => $votes->vote($otherRoom, $ann, 'v1.jpg', 'D')) === 409);

check('finishing moves items to the winning tiers; ones with no votes and already ranked ones stay put',
    $votes->finish($roomId) && $store->tierData($voteList) === ['S' => [], 'A' => [], 'B' => ['v1.jpg'], 'C' => ['v2.jpg'], 'D' => ['ranked.jpg'], 'L' => ['v3.jpg']]);
check('the list is unlocked afterwards', $store->openRoom($voteList) === null);
check('no votes or joins after the end', statusOf(fn () => $votes->vote($roomId, $ann, 'v1.jpg', 'D')) === 409
    && statusOf(fn () => $votes->addVoter($roomId, 'Late', $now)) === 409 && !$votes->finish($roomId));
$results = $votes->results($roomId);
check('results show the votes on each item', $results['B'] === [['file_name' => 'v1.jpg', 'votes' => ['B' => 2]]] && $votes->voterCount($roomId) === 2
    && $results['C'] === [['file_name' => 'v2.jpg', 'votes' => ['C' => 1]]] && $results[''] === [['file_name' => 'v3.jpg', 'votes' => []]]);
check('a finished vote is not shown as Final Showdown results', $showdowns->latestResultsForList($voteList) === null
    && $votes->latestCodeForList($voteList) === $room['room_code']);

$store->saveTiers($voteList, ['S' => ['v1.jpg', 'v2.jpg']]);
$final = (int) $showdowns->start($voteList)['showdown_id'];
check('a vote cannot start over an open Final Showdown', statusOf(fn () => $votes->start($voteList, false)) === 409);
$cat = $showdowns->addVoter($final, 'Cat');
check('Final Showdown rooms refuse tier votes and group vote joins', statusOf(fn () => $votes->vote($final, $cat, 'v1.jpg', 'S')) === 409
    && statusOf(fn () => $votes->addVoter($final, 'Dan', $now)) === 409);
$showdowns->startVoting($final);
check('a Final Showdown still works, and keeps the group vote results',
    $showdowns->submit($final, $cat, ['v2.jpg', 'v1.jpg']) && $showdowns->latestResultsForList($voteList)['top'][0]['file_name'] === 'v2.jpg'
    && $votes->latestCodeForList($voteList) === $room['room_code']);

$again = $votes->start($voteList, false);
check('a vote on everything includes ranked items', count($showdowns->itemNames((int) $again['showdown_id'])) === 4);
$annAgain = $votes->addVoter((int) $again['showdown_id'], 'Ann', $now);
$showdowns->startVoting((int) $again['showdown_id']);
$votes->goTo((int) $again['showdown_id'], 3);
$votes->vote((int) $again['showdown_id'], $annAgain, 'v3.jpg', 'B');
$votes->finish((int) $again['showdown_id']);
check('only the latest vote is kept per list, with its votes', $showdowns->byCode($room['room_code']) === null
    && $votes->latestCodeForList($voteList) === $again['room_code'] && $votes->voterCount($roomId) === 0);

for ($i = 0; $i < TierVoteStore::MAX_VOTERS - 1; $i++) {
    $votes->addVoter($otherRoom, "Voter $i", $now);
}
check('a room holds a limited number of people', statusOf(fn () => $votes->addVoter($otherRoom, 'One more', $now)) === 409);
$showdowns->cancel($otherRoom);
check('cancelling removes the room and leaves the tiers alone', $store->openRoom($otherList) === null && $store->tierData($otherList)['L'] === ['v1.jpg']);

echo "Share links\n";
$sharedList = $store->createList(77, 'newbie', 'shared list');
check('a list is not shared until its owner shares it', $store->shareToken($sharedList, 77) === null && $store->sharedList('') === null);
$token = $store->share($sharedList, 77);
check('sharing makes a long random token that opens that list', preg_match('/^[a-f0-9]{32}$/D', $token) === 1
    && (int) ($store->sharedList($token)['list_id'] ?? 0) === $sharedList);
check('sharing again keeps the same link', $store->share($sharedList, 77) === $token);
check('another account can neither share, unshare nor read the link', statusOf(fn () => $store->share($sharedList, 78)) === 404
    && statusOf(fn () => $store->unshare($sharedList, 78)) === 404 && $store->shareToken($sharedList, 78) === null && $store->sharedList($token) !== null);
$store->unshare($sharedList, 77);
check('the link stops working when sharing is turned off', $store->sharedList($token) === null && $store->shareToken($sharedList, 77) === null);
$newToken = $store->share($sharedList, 77);
check('sharing again makes a new link; the old one stays dead', $newToken !== $token && $store->sharedList($token) === null);
$store->deleteList($sharedList, 77);
check('deleting the list ends its link', $store->sharedList($newToken) === null);

echo "Room code migration\n";
$old = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$old->exec('CREATE TABLE showdowns (showdown_id INTEGER PRIMARY KEY, room_code CHAR(6) NOT NULL UNIQUE)');
$insert = $old->prepare('INSERT INTO showdowns VALUES (?, ?)');
for ($i = 1; $i <= 3000; $i++) {
    $insert->execute([$i, 'A' . str_pad((string) $i, 5, '0', STR_PAD_LEFT)]);
}
$old->exec((string) file_get_contents(MODULES_ROOT . '/tierlist/migrations/010_short_room_codes.sql'));
$codes = $old->query('SELECT room_code FROM showdowns')->fetchAll(PDO::FETCH_COLUMN);
check('existing rooms get distinct four-digit codes', count(array_unique($codes)) === 3000 && preg_grep('/^\d{4}$/D', $codes, PREG_GREP_INVERT) === []);

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
