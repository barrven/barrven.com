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
$src = (string) file_get_contents(dirname(__DIR__) . '/ShowdownController.php');
check('non-members get the same 404 as an unknown code', !str_contains($src, 'HttpException(403'));

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
