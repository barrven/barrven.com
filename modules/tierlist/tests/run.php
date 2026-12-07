<?php

declare(strict_types=1);

/**
 * Dependency-free test runner:  php modules/tierlist/tests/run.php
 * Exits non-zero if any check fails. Uses an in-memory database, never storage/db.
 */

require dirname(__DIR__, 3) . '/src/bootstrap.php';

use Core\ClientIp;
use Modules\Tierlist\AuditLog;
use Modules\Tierlist\Session;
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

echo "Session\n";
$id = $store->createUser('sam', 'sam@example.com', 'hash');
$account = $store->findUserById($id);
$now = 1_000_000;
$session = ['id' => $id, 'v' => (int) $account['session_version'], 'login_at' => $now, 'seen' => $now];

check('a fresh session is valid', Session::valid($session, $account, $now + 10));
check('no session is invalid', !Session::valid(null, $account, $now));
check('a deleted account is invalid', !Session::valid($session, null, $now));
check('a session for another account is invalid', !Session::valid(['id' => $id + 1] + $session, $account, $now));
check('an old-format session (no version) is invalid', !Session::valid(['id' => $id, 'username' => 'sam'], $account, $now));
check('idle too long is invalid', !Session::valid($session, $account, $now + Session::IDLE_SECONDS + 1));
check('just inside the idle limit is valid', Session::valid($session, $account, $now + Session::IDLE_SECONDS));
$busy = ['seen' => $now + Session::MAX_SECONDS] + $session;
check('past the absolute limit is invalid even if active', !Session::valid($busy, $account, $now + Session::MAX_SECONDS + 1));
check('string ids are rejected', !Session::valid(['id' => (string) $id] + $session, $account, $now));

$store->setPassword($id, 'newhash');
$after = $store->findUserById($id);
check('a password reset bumps session_version', (int) $after['session_version'] === (int) $account['session_version'] + 1);
check('a session from before the reset is no longer valid', !Session::valid($session, $after, $now + 10));

echo "Registration\n";
$legacy = $pdo->prepare("INSERT INTO users (username, home_directory) VALUES ('oldtimer', '')");
$legacy->execute();
check('a password-less legacy username still exists as a taken name', $store->findUserByName('OldTimer') !== null);
check('Store has no way to claim a legacy account', !method_exists($store, 'claimUser'));

$legacyId = (int) $store->findUserByName('oldtimer')['user_id'];
$pdo->prepare('INSERT INTO lists (user_id, list_name) VALUES (?, ?)')->execute([$legacyId, 'old list']);
check('passwordlessUsers lists only accounts with no password', array_column($store->passwordlessUsers(), 'username') === ['oldtimer']);
check('deletePasswordless refuses an account that has a password', !$store->deletePasswordless($id));
check('the password account is still there', $store->findUserById($id) !== null);
check('deletePasswordless removes the legacy account', $store->deletePasswordless($legacyId));
check('the legacy account is gone', $store->findUserByName('oldtimer') === null);
check('its lists were removed with it', (int) $pdo->query('SELECT COUNT(*) FROM lists WHERE user_id = ' . $legacyId)->fetchColumn() === 0);

echo "Client IP\n";
check('a spoofed CF header from a non-Cloudflare address is ignored',
    ClientIp::resolve(['REMOTE_ADDR' => '203.0.113.9', 'HTTP_CF_CONNECTING_IP' => '198.51.100.7']) === '203.0.113.9');
check('the CF header is believed from a Cloudflare address',
    ClientIp::resolve(['REMOTE_ADDR' => '172.67.10.10', 'HTTP_CF_CONNECTING_IP' => '198.51.100.7']) === '198.51.100.7');
check('audit log lines cannot be forged with newlines', !str_contains(AuditLog::clean("a\nb"), "\n"));

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
