<?php

declare(strict_types=1);

/**
 * Dependency-free test runner:  php modules/tierlist/tests/run.php
 * Exits non-zero if any check fails. Uses an in-memory database, never storage/db.
 */

require dirname(__DIR__, 3) . '/src/bootstrap.php';

use Core\ClientIp;
use Modules\Tierlist\AuditLog;
use Modules\Tierlist\Store;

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

echo "Client IP\n";
check('a spoofed CF header from a non-Cloudflare address is ignored',
    ClientIp::resolve(['REMOTE_ADDR' => '203.0.113.9', 'HTTP_CF_CONNECTING_IP' => '198.51.100.7']) === '203.0.113.9');
check('the CF header is believed from a Cloudflare address',
    ClientIp::resolve(['REMOTE_ADDR' => '172.67.10.10', 'HTTP_CF_CONNECTING_IP' => '198.51.100.7']) === '198.51.100.7');
check('audit log lines cannot be forged with newlines', !str_contains(AuditLog::clean("a\nb"), "\n"));

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
