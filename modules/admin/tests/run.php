<?php

declare(strict_types=1);

/**
 * Dependency-free test runner:  php modules/admin/tests/run.php
 * Exits non-zero if any check fails. Uses an in-memory database, never storage/db.
 */

require dirname(__DIR__, 3) . '/src/bootstrap.php';

use Modules\Admin\Audit;
use Modules\Admin\Devices;
use Modules\Admin\Guard;
use Modules\Admin\StatsView;
use Modules\Admin\Store;
use Modules\Admin\Totp;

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

echo "TOTP (RFC 6238 test vectors, secret '12345678901234567890')\n";
$secret = Totp::base32Encode('12345678901234567890');
check('base32 encodes the RFC secret', $secret === 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ');
check('base32 round-trips', Totp::base32Decode($secret) === '12345678901234567890');
check('base32 decode ignores spaces and case', Totp::base32Decode('gezd gnbv') === Totp::base32Decode('GEZDGNBV'));
check('base32 decode rejects junk', Totp::base32Decode('abc!1') === null);
check('code at t=59', Totp::code($secret, intdiv(59, 30)) === '287082');
check('code at t=1111111109', Totp::code($secret, intdiv(1111111109, 30)) === '081804');
check('code at t=1234567890', Totp::code($secret, intdiv(1234567890, 30)) === '005924');

$now = 1234567890;
$step = intdiv($now, 30);
check('accepts the current code', Totp::verify($secret, '005924', 0, $now) === $step);
check('accepts spaces in the code', Totp::verify($secret, '005 924', 0, $now) === $step);
check('accepts one step of drift (previous)', Totp::verify($secret, Totp::code($secret, $step - 1), 0, $now) === $step - 1);
check('accepts one step of drift (next)', Totp::verify($secret, Totp::code($secret, $step + 1), 0, $now) === $step + 1);
check('rejects two steps of drift', Totp::verify($secret, Totp::code($secret, $step - 2), 0, $now) === null);
check('rejects a wrong code', Totp::verify($secret, '000000', 0, $now) === null);
check('rejects non-numeric / wrong length', Totp::verify($secret, 'abcdef', 0, $now) === null && Totp::verify($secret, '12345', 0, $now) === null);
check('rejects replay of an already-used step', Totp::verify($secret, '005924', $step, $now) === null);
check('generated secrets are 32 base32 chars', (bool) preg_match('/^[A-Z2-7]{32}$/', Totp::generateSecret()));
check('otpauth URI carries secret and issuer', str_contains(Totp::uri('ABC', 'me@x.com', 'barrven'), 'secret=ABC&issuer=barrven'));

echo "Guard\n";
$now = 1_000_000;
$good = ['id' => 1, 'v' => 0, 'login_at' => $now - 100, 'seen' => $now - 10];
check('fresh session is valid', Guard::sessionValid($good, $now));
check('null / garbage session is invalid', !Guard::sessionValid(null, $now) && !Guard::sessionValid('x', $now) && !Guard::sessionValid([], $now));
check('idle session expires', !Guard::sessionValid(['seen' => $now - Guard::IDLE_SECONDS - 1] + $good, $now));
check('session at the idle limit is still valid', Guard::sessionValid(['seen' => $now - Guard::IDLE_SECONDS] + $good, $now));
check('old session expires even if active', !Guard::sessionValid(['login_at' => $now - Guard::MAX_SECONDS - 1] + $good, $now));
check('a session without a generation is invalid', !Guard::sessionValid(array_diff_key($good, ['v' => 1]), $now));
check('string id is rejected', !Guard::sessionValid(['id' => '1'] + $good, $now));
check('owner satisfies editor', Guard::roleAtLeast('owner', 'editor'));
check('editor does not satisfy owner', !Guard::roleAtLeast('editor', 'owner'));
check('unknown role gets nothing', !Guard::roleAtLeast('hacker', 'editor') && !Guard::roleAtLeast('owner', 'hacker'));

echo "Store (in-memory database)\n";
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec('PRAGMA foreign_keys = ON');
$pdo->exec((string) file_get_contents(dirname(__DIR__) . '/migrations/001_admins.sql'));
$pdo->exec((string) file_get_contents(dirname(__DIR__) . '/migrations/002_devices.sql'));
$pdo->exec((string) file_get_contents(dirname(__DIR__) . '/migrations/003_session_version.sql'));
$store = new Store($pdo);

$id = $store->create('Boss', 'boss@example.com', 'hash', 'SECRET', 'owner');
check('create returns an id', $id > 0);
check('username lookup is case-insensitive', ($store->findByUsername('boss')['admin_id'] ?? null) == $id);
check('unknown username returns null', $store->findByUsername('nobody') === null);

$store->setRole($id, 'editor');
check('setRole demotes to editor', ($store->findById($id)['role'] ?? null) === 'editor');
$store->setRole($id, 'owner');
check('setRole promotes to owner', ($store->findById($id)['role'] ?? null) === 'owner');

try {
    $store->create('BOSS', 'x@example.com', 'hash', 'S', 'owner');
    check('duplicate username is refused', false);
} catch (PDOException) {
    check('duplicate username is refused', true);
}

for ($i = 0; $i < 4; $i++) {
    $store->recordFailure($id, 5, 900);
}
$row = $store->findById($id);
check('four failures do not lock', (int) $row['locked_until'] === 0 && (int) $row['failed_logins'] === 4);
$store->recordFailure($id, 5, 900);
$row = $store->findById($id);
check('fifth failure locks for the configured time', (int) $row['locked_until'] > time() + 800 && (int) $row['failed_logins'] === 0);

$store->recordLogin($id, 42);
$row = $store->findById($id);
check('login clears lockout and stores the TOTP step', (int) $row['locked_until'] === 0 && (int) $row['totp_last_step'] === 42 && $row['last_login_at'] !== null);

$store->resetCredentials($id, 'newhash', 'NEWSECRET');
$row = $store->findById($id);
check('reset replaces password hash and secret, clears step', $row['password_hash'] === 'newhash' && $row['totp_secret'] === 'NEWSECRET' && (int) $row['totp_last_step'] === 0);

echo "Session generation\n";
$row = $store->findById($id);
$sess = Guard::newSession($row, 500);
check('a new session records the generation', $sess['v'] === (int) $row['session_version'] && !isset($sess['device']));
check('a session of the current generation is current', Guard::sessionCurrent($sess, $row, false));
$store->resetCredentials($id, 'newerhash', 'NEWERSECRET');
$row = $store->findById($id);
check('a credential reset ends sessions that are already signed in', !Guard::sessionCurrent($sess, $row, false));
check('a session started after the reset is current', Guard::sessionCurrent(Guard::newSession($row, 600), $row, false));
$v = $store->signOutEverywhere($id);
check('sign out everywhere bumps the generation', $v === (int) $row['session_version'] + 1 && !Guard::sessionCurrent(Guard::newSession($row, 600), $store->findById($id), false));
$row = $store->findById($id);
$devSess = Guard::newSession($row, 700, 99);
check('a device session is current while its device lives', Guard::sessionCurrent($devSess, $row, true));
check('a device session ends when its device is forgotten', !Guard::sessionCurrent($devSess, $row, false));
check('a disabled admin has no current session', !Guard::sessionCurrent(Guard::newSession($row, 700), ['disabled' => 1] + $row, false));
$guardSrc = (string) file_get_contents(dirname(__DIR__) . '/Guard.php');
check('Guard::current() checks the generation', str_contains($guardSrc, 'self::sessionCurrent($session, $admin, $deviceAlive)'));

$store->audit('test', $id, 'Boss', 'target', '1.2.3.4');
check('audit rows are stored and listed newest first', ($store->recentAudit(5)[0]['action'] ?? '') === 'test');

echo "Remembered devices\n";
$other = $store->create('Other', 'o@example.com', 'hash', 'S2', 'owner');
$t0 = 1_000_000;
$d1 = $store->createDevice($id, Devices::hash('tok1'), 'Firefox on Linux', '1.2.3.4', $t0, Devices::TTL);
$d2 = $store->createDevice($other, Devices::hash('tok2'), 'Chrome on Windows', '5.6.7.8', $t0, Devices::TTL);
check('remember lasts 90 days', Devices::DAYS === 90 && Devices::TTL === 7_776_000);
check('a live device is found by its token hash', ($store->findDevice(Devices::hash('tok1'), $t0 + 100)['device_id'] ?? null) == $d1);
check('the raw token is not what is stored', $store->findDevice('tok1', $t0 + 100) === null);
check('a device is valid on day 89', $store->findDevice(Devices::hash('tok1'), $t0 + 89 * 86400) !== null);
check('a device expires after 90 days', $store->findDevice(Devices::hash('tok1'), $t0 + Devices::TTL) === null
    && $store->devicesFor($id, $t0 + Devices::TTL) === []);
check('devices are listed per admin', count($store->devicesFor($id, $t0 + 1)) === 1 && ($store->devicesFor($id, $t0 + 1)[0]['label'] ?? '') === 'Firefox on Linux');
check("one admin cannot forget another admin's device", !$store->deleteDevice($id, $d2) && $store->findDevice(Devices::hash('tok2'), $t0 + 1) !== null);
check('forgetting a device stops its token', $store->deleteDevice($id, $d1) && $store->findDevice(Devices::hash('tok1'), $t0 + 1) === null);
$store->createDevice($id, Devices::hash('tok3'), 'x', '', $t0, Devices::TTL);
$store->resetCredentials($id, 'h', 'S');
check('a forgotten device is no longer alive', !$store->deviceAlive($id, $d1, $t0 + 1) && $store->deviceAlive($other, $d2, $t0 + 1) && !$store->deviceAlive($id, $d2, $t0 + 1));
check('resetting credentials forgets every device of that admin, only', $store->devicesFor($id, $t0 + 1) === [] && count($store->devicesFor($other, $t0 + 1)) === 1);
$store->createDevice($other, Devices::hash('old'), 'x', '', $t0 - 2 * Devices::TTL, Devices::TTL);
$store->createDevice($other, Devices::hash('new'), 'x', '', $t0, Devices::TTL);
check('expired devices are purged when a new one is made', $store->findDevice(Devices::hash('old'), 0) === null);
check('user agents become short labels', Devices::label('Mozilla/5.0 (X11; Linux x86_64; rv:120.0) Gecko/20100101 Firefox/120.0') === 'Firefox on Linux'
    && Devices::label('Mozilla/5.0 (Windows NT 10.0) AppleWebKit Chrome/120 Safari/537 Edg/120') === 'Edge on Windows'
    && Devices::label('') === 'Browser on unknown system');

echo "Audit\n";
check('clean strips newlines so log lines cannot be forged', !str_contains(Audit::clean("a\nb\r[x]"), "\n"));
check('clean caps length', mb_strlen(Audit::clean(str_repeat('x', 1000))) === 200);

echo "StatsView (visitor stats on the dashboard)\n";
check('counts are compact past 10,000', StatsView::count(1284) === '1,284' && StatsView::count(12_900) === '12.9K' && StatsView::count(20_000) === '20K' && StatsView::count(3_400_000) === '3.4M');
check('durations read naturally', StatsView::duration(45_000) === '45s' && StatsView::duration(185_000) === '3m 05s' && StatsView::duration(3_720_000) === '1h 02m' && StatsView::duration(null) === '–');
check('percent', StatsView::percent(0.456) === '46%' && StatsView::percent(null) === '–');
check('delta up and down', StatsView::delta(120, 100) === ['text' => '+20%', 'up' => true, 'good' => true]
    && StatsView::delta(80, 100) === ['text' => '−20%', 'up' => false, 'good' => false]);
check('delta where down is good (bounce rate)', StatsView::delta(0.4, 0.5, false)['good'] === true);
check('no delta without a previous period', StatsView::delta(5, 0) === null && StatsView::delta(null, 3) === null);
check('axis scales to clean steps', StatsView::scale(0) === [4, 1] && StatsView::scale(7) === [8, 2] && StatsView::scale(37) === [40, 10] && StatsView::scale(1234) === [2000, 500]);
$chart = StatsView::trafficChart([
    ['key' => '2026-12-04', 'visitors' => 3, 'views' => 9],
    ['key' => '2026-12-05', 'visitors' => 5, 'views' => 12],
], false);
check('chart has a band per day with tooltip data and a legend',
    substr_count($chart, 'class="chart-band"') === 2 && str_contains($chart, 'data-tip-label="Sat, Dec 5"')
    && str_contains($chart, '&quot;Visitors&quot;,5') && str_contains($chart, 'key-line') && str_contains($chart, 'key-column'));
check('columns are scaled to the axis maximum', str_contains($chart, 'height: 60%') && str_contains($chart, 'height: 45%'));
check('hour chart has 24 bands and 4 ticks', substr_count(StatsView::hoursChart(array_fill(0, 24, 1)), 'class="chart-band"') === 24
    && substr_count(StatsView::hoursChart(array_fill(0, 24, 1)), '<span style="left') === 4);
$partial = StatsView::trafficChart([
    ['key' => '9', 'visitors' => 2, 'views' => 4],
    ['key' => '10', 'visitors' => 3, 'views' => 6],
    ['key' => '11', 'visitors' => null, 'views' => null],
], true);
check('hours still to come get no column, tooltip or line point', substr_count($partial, 'data-tip=') === 2
    && str_contains($partial, 'chart-band is-future') && substr_count(explode('points="', $partial)[1], ',') === 2);
check('chart output never contains raw tags from data', !str_contains(StatsView::trafficChart([['key' => '2026-12-05', 'visitors' => 1, 'views' => 1]], false), '<script'));

echo "Donations page\n";
$def = require dirname(__DIR__) . '/module.php';
$paths = array_map(static fn (array $r): string => $r[0] . ' ' . $r[1], $def['routes']);
check('GET /admin/donations is routed', in_array('GET /admin/donations', $paths, true));
check('no donations route changes anything (read-only page)', array_filter($paths, static fn (string $p): bool => str_contains($p, '/admin/donations') && !str_starts_with($p, 'GET ')) === []);
$src = (string) file_get_contents(dirname(__DIR__) . '/DonationsController.php');
check('the controller requires the owner role first', preg_match("/function index\\(\\): Response\\s*\\{\\s*Guard::require\\('owner'\\);/", $src) === 1);

echo "Quiz questions page\n";
foreach (['GET /admin/questions', 'GET /admin/questions/{id:\d+}', 'POST /admin/questions/{id:\d+}/comments/{comment:\d+}/delete'] as $route) {
    check("$route is routed", in_array($route, $paths, true));
}
$src = (string) file_get_contents(dirname(__DIR__) . '/QuestionsController.php');
check('every action requires the owner role first', preg_match_all('/public function \w+\([^)]*\): Response\s*\{\s*(?:\$admin = )?Guard::require\(\'owner\'\);/', $src) === substr_count($src, 'public function'));
check('deleting a comment is audited', str_contains($src, "Audit::record('quiz.comment-deleted'"));

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
