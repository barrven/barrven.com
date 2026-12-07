<?php

declare(strict_types=1);

/**
 * Dependency-free test runner:  php modules/feedback/tests/run.php
 * Exits non-zero if any check fails. Uses an in-memory database, never storage/db.
 */

require dirname(__DIR__, 3) . '/src/bootstrap.php';

use Core\HttpException;
use Modules\Feedback\RateLimiter;
use Modules\Feedback\Store;
use Modules\Feedback\Submission;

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

function memoryDb(): PDO
{
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $files = glob(dirname(__DIR__) . '/migrations/*.sql') ?: [];
    sort($files, SORT_NATURAL);
    foreach ($files as $file) {
        $pdo->exec((string) file_get_contents($file));
    }

    return $pdo;
}

function rejects(array|string $payload): ?string
{
    try {
        Submission::validate($payload);
    } catch (HttpException $e) {
        return $e->getMessage();
    }

    return null;
}

$base = ['product' => 'Metronome Pro', 'version' => '2.1.0', 'message' => 'It crashes on start.'];

echo "Submission\n";
$ok = Submission::validate($base);
check('minimal payload is accepted with defaults', $ok['client'] === 'native' && $ok['type'] === 'other' && $ok['open_modules'] === [] && $ok['custom'] === [] && $ok['contact_email'] === null);
check('product, version and message are required', rejects(['version' => '1', 'message' => 'x']) !== null && rejects(['product' => 'A', 'message' => 'x']) !== null && rejects(['product' => 'A', 'version' => '1']) !== null);
check('whitespace-only message is missing', rejects(['message' => "  \n "] + $base) !== null);
check('non-object payload is refused', rejects('hi') !== null && rejects([1, 2]) !== null);
check('product name is restricted', rejects(['product' => '<script>'] + $base) !== null);
check('unknown type is refused', rejects(['type' => 'rant'] + $base) !== null);
check('type is case-insensitive', Submission::validate(['type' => 'BUG'] + $base)['type'] === 'bug');
check('unknown client is refused', rejects(['client' => 'mobile'] + $base) !== null);
check('bad email is refused', rejects(['contact_email' => 'nope'] + $base) !== null);
check('good email is kept', Submission::validate(['contact_email' => 'a@b.co'] + $base)['contact_email'] === 'a@b.co');
check('long fields are truncated', mb_strlen(Submission::validate(['summary' => str_repeat('é', 500)] + $base)['summary']) === 200);
check('control characters are stripped', Submission::validate(['message' => "a\x00b\x07c\nd"] + $base)['message'] === "abc\nd");
check('unknown fields are ignored', !array_key_exists('evil', Submission::validate(['evil' => 1] + $base)));
check('open_modules must be a list', rejects(['open_modules' => 'editor'] + $base) !== null && rejects(['open_modules' => ['a' => 'b']] + $base) !== null);
check('open_modules is capped and non-strings dropped', count(Submission::validate(['open_modules' => array_merge(array_fill(0, 80, 'm'), [5, ['x']])] + $base)['open_modules']) === Submission::MAX_MODULES);
check('custom must be an object', rejects(['custom' => ['a', 'b']] + $base) !== null);
$custom = Submission::validate(['custom' => ['gpu' => 'M2', 'beta' => true, 'nested' => ['x' => 1]]] + $base)['custom'];
check('custom keeps scalars, drops nested, stringifies booleans', $custom === ['gpu' => 'M2', 'beta' => 'true']);

echo "Store\n";
$db = memoryDb();
$store = new Store($db);
$id = $store->add(Submission::validate($base + ['open_modules' => ['mixer', 'sampler'], 'custom' => ['gpu' => 'M2'], 'summary' => 'Crash']), 'hash', 1000);
$row = $store->find($id);
check('stores and reads a submission', $row['product'] === 'Metronome Pro' && $row['read_at'] === null && $row['status'] === 'new');
check('modules and custom round-trip as JSON', json_decode($row['open_modules'], true) === ['mixer', 'sampler'] && json_decode($row['custom'], true) === ['gpu' => 'M2']);
$store->addAttachment($id, 'screenshot', 'shot.png', str_repeat('a', 32) . '.png', 'image/png', 10);
check('attachments are listed', count($store->attachments($id)) === 1);
check('unread count', $store->unreadCount() === 1);
$store->markRead($id, 2000);
check('markRead clears unread', $store->unreadCount() === 0 && $store->find($id)['read_at'] === 2000);
$store->markRead($id, 3000);
check('markRead keeps the first read time', $store->find($id)['read_at'] === 2000);
$store->markUnread($id);
check('markUnread', $store->unreadCount() === 1);
$store->update($id, 'triaged', 'looking');
check('status and notes save', $store->find($id)['status'] === 'triaged' && $store->find($id)['notes'] === 'looking');
$store->update($id, 'bogus', '');
check('invalid status falls back to new', $store->find($id)['status'] === 'new');
check('filter by product and unread', count($store->list(['product' => 'Metronome Pro', 'unread' => true])) === 1 && count($store->list(['product' => 'Other'])) === 0);
check('search escapes LIKE wildcards', count($store->list(['q' => '%'])) === 0 && count($store->list(['q' => 'crashes'])) === 1);
check('products are listed', $store->products() === ['Metronome Pro']);
check('delete returns file names and cascades', $store->delete($id) === [str_repeat('a', 32) . '.png'] && $store->attachments($id) === [] && $store->find($id) === null);

echo "Unread reminder (threshold " . Store::REMINDER_THRESHOLD . ")\n";
$db = memoryDb();
$store = new Store($db);
$ids = [];
$due = [];
for ($i = 1; $i <= Store::REMINDER_THRESHOLD; $i++) {
    $ids[] = $store->add(Submission::validate($base), 'h', $i);
    $due[] = $store->reminderDue();
}
check('no reminder below the threshold', array_slice($due, 0, -1) === array_fill(0, Store::REMINDER_THRESHOLD - 1, false));
check('reminder fires when the threshold is reached', end($due) === true);
$store->add(Submission::validate($base), 'h', 10);
check('no second reminder while still above the threshold', $store->reminderDue() === false);
$store->markRead($ids[0]);
$store->markRead($ids[1]);
check('reading some resets the flag below the threshold', $store->unreadCount() === Store::REMINDER_THRESHOLD - 1);
$store->add(Submission::validate($base), 'h', 11);
check('the next batch of five reminds again', $store->reminderDue() === true);
$store->reminderFailed();
check('a failed send is retried on the next submission', $store->reminderDue() === true);
$store->markAllRead();
check('markAllRead leaves nothing unread and re-arms', $store->unreadCount() === 0 && $store->reminderDue() === false);

echo "RateLimiter\n";
$db = memoryDb();
$t = 10_000;
$limiter = new RateLimiter($db, 2, 3, static function () use (&$t): int { return $t; });
check('first two from one client pass', $limiter->attempt('1.1.1.1') === null && $limiter->attempt('1.1.1.1') === null);
$blocked = $limiter->attempt('1.1.1.1');
check('third from one client is blocked per client', $blocked !== null && $blocked['scope'] === 'client' && $blocked['retry_after'] === 3600);
check('another client still passes', $limiter->attempt('2.2.2.2') === null);
$blocked = $limiter->attempt('3.3.3.3');
check('global cap blocks everyone', $blocked !== null && $blocked['scope'] === 'global');
$t += 3601;
check('global cap still holds after an hour', ($limiter->attempt('1.1.1.1')['scope'] ?? '') === 'global');
$t += 86400;
check('old rows are pruned after a day', $limiter->attempt('4.4.4.4') === null && (int) $db->query('SELECT COUNT(*) FROM feedback_requests')->fetchColumn() === 1);
$db2 = memoryDb();
$perClient = new RateLimiter($db2, 1, 0, static function () use (&$t): int { return $t; });
$perClient->attempt('1.1.1.1');
$t += 3601;
check('client limit frees after an hour', $perClient->attempt('1.1.1.1') === null);
check('a limit of 0 disables it', (function () use ($db): bool { $l = new RateLimiter($db, 0, 0); for ($i = 0; $i < 50; $i++) { if ($l->attempt('x') !== null) { return false; } } return true; })());

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
