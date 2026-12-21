<?php

declare(strict_types=1);

/**
 * Dependency-free test runner:  php modules/analytics/tests/run.php
 * Exits non-zero if any check fails. Uses an in-memory database, never storage/db.
 */

require dirname(__DIR__, 3) . '/src/bootstrap.php';

use Modules\Analytics\Collector;
use Modules\Analytics\Countries;
use Modules\Analytics\IpLabels;
use Modules\Analytics\Report;
use Modules\Analytics\Source;
use Modules\Analytics\Store;
use Modules\Analytics\UserAgent;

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
    $files = glob(dirname(__DIR__) . '/migrations/*.sql') ?: [];
    sort($files, SORT_NATURAL);
    foreach ($files as $file) {
        $pdo->exec((string) file_get_contents($file));
    }

    return $pdo;
}

const IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1';
const WIN_CHROME = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
const MAC_SAFARI = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.1 Safari/605.1.15';

echo "UserAgent\n";
check('iPhone Safari is a mobile iOS Safari', UserAgent::parse(IPHONE) === ['browser' => 'Safari', 'os' => 'iOS', 'device' => 'mobile']);
check('Windows Chrome is a desktop', UserAgent::parse(WIN_CHROME) === ['browser' => 'Chrome', 'os' => 'Windows', 'device' => 'desktop']);
check('a Mac with a touch screen is an iPad', UserAgent::parse(MAC_SAFARI, true) === ['browser' => 'Safari', 'os' => 'iOS', 'device' => 'tablet']);
check('Edge, Firefox and Samsung Internet are told apart from Chrome',
    UserAgent::parse(WIN_CHROME . ' Edg/131.0')['browser'] === 'Edge'
    && UserAgent::parse('Mozilla/5.0 (X11; Linux x86_64; rv:133.0) Gecko/20100101 Firefox/133.0')['browser'] === 'Firefox'
    && UserAgent::parse('Mozilla/5.0 (Linux; Android 14; SM-S918B) AppleWebKit/537.36 (KHTML, like Gecko) SamsungBrowser/25.0 Chrome/121.0 Mobile Safari/537.36')['browser'] === 'Samsung Internet');
check('Android without "Mobile" is a tablet', UserAgent::parse('Mozilla/5.0 (Linux; Android 13; SM-X700) AppleWebKit/537.36 Chrome/120.0 Safari/537.36')['device'] === 'tablet');
check('a small screen with a desktop UA counts as mobile', UserAgent::parse('Mozilla/5.0 (X11; Linux x86_64) Firefox/133.0', false, 400)['device'] === 'mobile');
check('crawlers, previewers, tools and headless browsers are bots',
    UserAgent::isBot('Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)')
    && UserAgent::isBot('facebookexternalhit/1.1') && UserAgent::isBot('curl/8.4.0') && UserAgent::isBot('python-requests/2.31')
    && UserAgent::isBot('Mozilla/5.0 HeadlessChrome/120.0') && UserAgent::isBot(''));
check('real browsers are not bots', !UserAgent::isBot(IPHONE) && !UserAgent::isBot(WIN_CHROME) && !UserAgent::isBot(MAC_SAFARI));

echo "Source\n";
check('search engine (any Google country domain)', Source::classify('https://www.google.co.uk/', 'barrven.com', false) === ['referrer' => 'google.co.uk', 'channel' => 'search']);
check('social', Source::classify('https://old.reddit.com/r/php/comments/x', 'barrven.com', false) === ['referrer' => 'reddit.com', 'channel' => 'social']);
check('AI assistants are their own channel', Source::classify('https://chatgpt.com/', 'barrven.com', false)['channel'] === 'ai');
check('other sites are referrals', Source::classify('https://example.org/links', 'barrven.com', false) === ['referrer' => 'example.org', 'channel' => 'referral']);
check('no referrer is direct', Source::classify('', 'barrven.com', false) === ['referrer' => '', 'channel' => 'direct']);
check('own site (with www/port) is direct, not a referral',
    Source::classify('https://www.barrven.com/blog', 'barrven.com', false)['channel'] === 'direct'
    && Source::classify('http://localhost:8000/x', 'localhost:8000', false)['channel'] === 'direct');
check('utm-tagged links are campaigns', Source::classify('https://t.co/abc', 'barrven.com', true) === ['referrer' => 't.co', 'channel' => 'campaign']);
check('display names merge domains', Source::name('google.ca') === 'Google' && Source::name('t.co') === 'X (Twitter)' && Source::name('example.org') === 'example.org');
check('junk referrers give no host', Source::host('javascript:alert(1)') === '' && Source::host('not a url') === '');

echo "Collector input cleaning\n";
check('paths are decoded and tidied', Collector::path('/blog/hello%20world/') === '/blog/hello world' && Collector::path('/') === '/');
check('admin pages and the beacon itself are never counted', Collector::path('/admin') === null && Collector::path('/admin/login') === null && Collector::path('/visit') === null);
check('"/administrator" is not mistaken for /admin', Collector::path('/administrator') === '/administrator');
check('invalid paths are refused', Collector::path('https://evil.example/x') === null && Collector::path('blog') === null && Collector::path('') === null);
check('backslash paths are refused', Collector::path('/\\evil.example') === null && Collector::path('/%5Cevil.example') === null && Collector::path('/a%5Cb') === null && Collector::path('//evil.example') === null);
check('control characters are stripped', Collector::path("/a\nb") === '/a b');
check('title loses the site-name suffix', Collector::title('Hello, world · ' . APP_NAME) === 'Hello, world');
check('language is the primary subtag', Collector::language('en-CA,en;q=0.9,fr;q=0.8') === 'en' && Collector::language('') === '');
check('country is believed only from Cloudflare',
    Collector::country(['REMOTE_ADDR' => '172.67.10.10', 'HTTP_CF_IPCOUNTRY' => 'ca']) === 'CA'
    && Collector::country(['REMOTE_ADDR' => '203.0.113.9', 'HTTP_CF_IPCOUNTRY' => 'CA']) === ''
    && Collector::country(['REMOTE_ADDR' => '172.67.10.10', 'HTTP_CF_IPCOUNTRY' => 'XX']) === '');
check('country names and flags', Countries::name('CA') === 'Canada' && Countries::name('') === 'Unknown' && Countries::flag('CA') === "\u{1F1E8}\u{1F1E6}" && Countries::flag('??') === '');

echo "Store: privacy\n";
$db = memoryDb();
$store = new Store($db);
$t0 = strtotime('2026-12-01 10:00:00');
$h1 = $store->visitorHash('198.51.100.7', IPHONE, '2026-12-01', $t0);
check('same visitor, same day: same hash', $store->visitorHash('198.51.100.7', IPHONE, '2026-12-01', $t0 + 3600) === $h1);
check('different browser: different hash', $store->visitorHash('198.51.100.7', WIN_CHROME, '2026-12-01', $t0) !== $h1);
check('the hash is not the IP', !str_contains($h1, '198') && strlen($h1) === 16);
$h2 = $store->visitorHash('198.51.100.7', IPHONE, '2026-12-02', $t0 + 86400);
check('same visitor, next day: unlinkable hash', $h2 !== $h1);
check("yesterday's salt is deleted on the first visit of a new day",
    $db->query('SELECT GROUP_CONCAT(day) FROM salts')->fetchColumn() === '2026-12-02');
check('salts are full-length', strlen((string) $db->query('SELECT salt FROM salts')->fetchColumn()) === 64);

echo "Store: views and visits\n";
$db = memoryDb();
$store = new Store($db);
$view = static fn (string $key, string $visitor, int $ts, string $path, array $extra = []): array => $extra + [
    'key' => $key, 'visitor' => $visitor, 'day' => date('Y-m-d', $ts), 'hour' => (int) date('G', $ts), 'ts' => $ts, 'path' => $path,
    'title' => '', 'referrer' => '', 'channel' => 'direct', 'utm_source' => '', 'utm_medium' => '', 'utm_campaign' => '',
    'country' => 'CA', 'browser' => 'Safari', 'os' => 'iOS', 'device' => 'mobile', 'screen' => 390, 'lang' => 'en',
];
$k = static fn (int $n): string => str_pad(dechex($n), 24, '0', STR_PAD_LEFT);
check('a view is recorded', $store->recordView($view($k(1), 'v1', $t0, '/blog', ['title' => 'Blog', 'referrer' => 'reddit.com', 'channel' => 'social'])));
check('the same beacon twice is ignored', !$store->recordView($view($k(1), 'v1', $t0, '/blog')));
$store->recordView($view($k(2), 'v1', $t0 + 600, '/blog/a'));
$store->recordView($view($k(3), 'v1', $t0 + 600 + Store::VISIT_GAP + 1, '/'));
$visits = $db->query('SELECT id, visit_id FROM views ORDER BY id')->fetchAll();
check('views within 30 minutes share a visit', (int) $visits[1]['visit_id'] === (int) $visits[0]['id']);
check('a longer gap starts a new visit, whose id is its first view', (int) $visits[2]['visit_id'] === (int) $visits[2]['id']);
check('titles are kept per path', $db->query("SELECT title FROM titles WHERE path = '/blog'")->fetchColumn() === 'Blog');

$store->recordLeave($k(1), 42_000, 80, $t0 + 60);
$store->recordLeave($k(1), 10_000, 50, $t0 + 70);
$row = $db->query("SELECT engaged_ms, scroll, updated_at FROM views WHERE view_key = '{$k(1)}'")->fetch();
check('time on page and scroll only go up', (int) $row['engaged_ms'] === 42_000 && (int) $row['scroll'] === 80 && (int) $row['updated_at'] === $t0 + 70);
$store->recordLeave($k(1), 99 * 3600 * 1000, 500, $t0 + 80);
$row = $db->query("SELECT engaged_ms, scroll FROM views WHERE view_key = '{$k(1)}'")->fetch();
check('time on page and scroll are capped', (int) $row['engaged_ms'] === Store::MAX_ENGAGED_MS && (int) $row['scroll'] === 100);
$store->recordLeave($k(2), 5000, 10, $t0 + 3 * 86400);
check('a stale view key can no longer be updated', (int) $db->query("SELECT engaged_ms FROM views WHERE view_key = '{$k(2)}'")->fetchColumn() === 0);

$db->exec("INSERT INTO views (view_key, visit_id, visitor, day, hour, ts, updated_at, path) VALUES ('flood', 1, 'flooder', '2026-12-01', 1, $t0, $t0, '/')");
$db->exec("WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < " . (Store::MAX_VIEWS_PER_VISITOR - 1) . ")
           INSERT INTO views (view_key, visit_id, visitor, day, hour, ts, updated_at, path) SELECT 'flood' || i, 1, 'flooder', '2026-12-01', 1, $t0, $t0, '/' FROM n");
check('one visitor can add at most ' . Store::MAX_VIEWS_PER_VISITOR . ' views a day', !$store->recordView($view($k(99), 'flooder', $t0 + 5, '/')));

$net = $store->clientHash('192.0.2.50', $t0);
check('the per-IP key is not the IP and changes daily', strlen($net) === 16 && !str_contains($net, '192')
    && $store->clientHash('192.0.2.50', $t0 + 60) === $net && $store->clientHash('192.0.2.50', $t0 + 86400) !== $net);
$net = $store->clientHash('192.0.2.50', $t0); // back to the first day's salt for the rest of this block
$db->exec("WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < " . (Store::MAX_VIEWS_PER_CLIENT - 1) . ")
           INSERT INTO view_clients (client, ts) SELECT '$net', $t0 FROM n");
check('a view under the per-IP cap is recorded and counted', $store->recordView($view($k(300), 'rotating1', $t0 + 6, '/', ['client' => $net]))
    && (int) $db->query("SELECT COUNT(*) FROM view_clients WHERE client = '$net'")->fetchColumn() === Store::MAX_VIEWS_PER_CLIENT);
check('one IP can add at most ' . Store::MAX_VIEWS_PER_CLIENT . ' views a day, whatever visitor cookie it sends',
    !$store->recordView($view($k(301), 'rotating2', $t0 + 7, '/', ['client' => $net])));
check('another IP is not affected', $store->recordView($view($k(302), 'rotating3', $t0 + 8, '/', ['client' => 'other-network'])));

$db->exec("INSERT INTO views (view_key, visit_id, visitor, day, hour, ts, updated_at, path) VALUES ('ancient', 1, 'x', '2020-01-01', 1, 1577880000, 1577880000, '/')");
$store->salt('2026-12-03', strtotime('2026-12-03 00:01'));
check('views older than the retention period are pruned on a new day', (int) $db->query("SELECT COUNT(*) FROM views WHERE view_key = 'ancient'")->fetchColumn() === 0);

echo "Store: consent\n";
$db = memoryDb();
$store = new Store($db);
$vidKey = Store::consentedVisitor(str_repeat('b', 32));
check('the consented visitor key is stable and not the cookie itself', $vidKey === Store::consentedVisitor(str_repeat('b', 32)) && strlen($vidKey) === 16 && !str_contains($vidKey, 'bbbb'));
$store->recordView($view($k(201), $vidKey, $t0, '/', ['consent' => true, 'ip' => '198.51.100.7', 'user_agent' => IPHONE]));
$store->recordView($view($k(202), 'anon1', $t0, '/', ['consent' => false, 'ip' => '203.0.113.5', 'user_agent' => WIN_CHROME]));
$rows = $db->query('SELECT view_key, consent, ip, user_agent FROM views ORDER BY id')->fetchAll();
check('with consent the IP and user agent are stored', (int) $rows[0]['consent'] === 1 && $rows[0]['ip'] === '198.51.100.7' && $rows[0]['user_agent'] === IPHONE);
check('without consent they are never stored, even if passed in', (int) $rows[1]['consent'] === 0 && $rows[1]['ip'] === null && $rows[1]['user_agent'] === null);
$store->recordView($view($k(203), $vidKey, $t0 + 3 * 86400, '/blog', ['consent' => true, 'ip' => '198.51.100.8', 'user_agent' => IPHONE]));
check('a consented visitor keeps the same key across days', (int) $db->query("SELECT COUNT(DISTINCT visitor) FROM views WHERE consent = 1")->fetchColumn() === 1);

// Accepting mid-visit: today's anonymous views become the consented visitor's.
$store->recordView($view($k(204), 'anon2', $t0 + 60, '/a'));
$store->recordView($view($k(205), 'anon2', $t0 + 120, '/b'));
$store->adopt('anon2', 'consented2', date('Y-m-d', $t0), '192.0.2.10', MAC_SAFARI);
$adopted = $db->query("SELECT visitor, consent, ip FROM views WHERE view_key IN ('{$k(204)}', '{$k(205)}')")->fetchAll();
check('accepting adopts the visit so far: one visitor, not two', count(array_unique(array_column($adopted, 'visitor'))) === 1 && $adopted[0]['visitor'] === 'consented2'
    && (int) $adopted[0]['consent'] === 1 && $adopted[1]['ip'] === '192.0.2.10');
check('other people\'s anonymous views are untouched', $db->query("SELECT visitor FROM views WHERE view_key = '{$k(202)}'")->fetchColumn() === 'anon1');

$db->exec("UPDATE views SET ts = ts - " . ((Store::IP_RETAIN_DAYS + 1) * 86400) . " WHERE view_key = '{$k(201)}'");
$store->salt('2026-12-09', $t0 + 8 * 86400);
$old = $db->query("SELECT ip, user_agent, path FROM views WHERE view_key = '{$k(201)}'")->fetch();
check('IP addresses and user agents are cleared after ' . Store::IP_RETAIN_DAYS . ' days; the view itself stays', $old['ip'] === null && $old['user_agent'] === null && $old['path'] === '/');
check('recent IPs are kept', $db->query("SELECT ip FROM views WHERE view_key = '{$k(203)}'")->fetchColumn() === '198.51.100.8');

echo "Store: visitor for a request\n";
$_COOKIE = [];
$who = $store->visitorFor('198.51.100.7', IPHONE, $t0);
check('without consent the visitor is today\'s anonymous hash',
    $who === ['visitor' => $store->visitorHash('198.51.100.7', IPHONE, date('Y-m-d', $t0), $t0), 'consent' => false]);
$_COOKIE = [Core\Consent::COOKIE => 'granted', Core\Consent::VISITOR_COOKIE => str_repeat('c', 32)];
$who = $store->visitorFor('198.51.100.7', IPHONE, $t0);
check('with consent it is the visitor cookie\'s hash', $who === ['visitor' => Store::consentedVisitor(str_repeat('c', 32)), 'consent' => true]);
$_COOKIE = [];

echo "Store: quiz ratings\n";
$db = memoryDb();
$store = new Store($db);
$q = ['course' => 'comptia-a-plus-core1', 'lesson' => 'what-is-a-cpu', 'lesson_title' => 'What Is a CPU', 'question' => 'What does a CPU do?'];
$ratingRows = static fn (): array => $db->query('SELECT visitor, consent, day, rating, question, lesson_title FROM quiz_ratings ORDER BY id')->fetchAll();
$store->recordRating('v1', false, $q, 'up', $t0);
check('a rating is stored with the question, lesson and visitor', $ratingRows() === [[
    'visitor' => 'v1', 'consent' => 0, 'day' => date('Y-m-d', $t0), 'rating' => 'up', 'question' => 'What does a CPU do?', 'lesson_title' => 'What Is a CPU',
]]);
$store->recordRating('v1', false, $q, 'down', $t0 + 60);
check('changing a rating replaces it: one row per visitor and question',
    count($ratingRows()) === 1 && $ratingRows()[0]['rating'] === 'down'
    && (int) $db->query('SELECT ts FROM quiz_ratings')->fetchColumn() === $t0 + 60);
$store->recordRating('v2', true, $q, 'up', $t0 + 120);
check('another visitor rating the same question adds a row', count($ratingRows()) === 2);
$store->recordRating('v1', false, $q, null, $t0 + 180);
check('removing a rating deletes that visitor\'s row only', array_column($ratingRows(), 'visitor') === ['v2']);
$store->recordRating('v1', false, $q, null, $t0 + 190);
check('removing a rating that is not there is harmless', count($ratingRows()) === 1);
$threw = false;
try {
    $store->recordRating('v1', false, $q, 'meh', $t0);
} catch (InvalidArgumentException) {
    $threw = true;
}
check('only up, down or null are accepted', $threw && count($ratingRows()) === 1);
check('the question key ties course, lesson and text together',
    Store::questionKey('a', 'b', 'q') !== Store::questionKey('a', 'c', 'q') && strlen(Store::questionKey('a', 'b', 'q')) === 16);
check('no IP address or user agent column exists for ratings',
    !array_intersect(['ip', 'user_agent'], array_column($db->query('PRAGMA table_info(quiz_ratings)')->fetchAll(), 'name')));

$store->recordRating('anon3', false, $q, 'up', $t0 + 200);
$store->recordRating('anon3', false, ['question' => 'Other?'] + $q, 'down', $t0 + 210);
$store->recordRating('v2', true, ['question' => 'Other?'] + $q, 'up', $t0 + 220);
$store->adopt('anon3', 'v2', date('Y-m-d', $t0), '192.0.2.10', MAC_SAFARI);
$mine = $db->query("SELECT question, rating, consent FROM quiz_ratings WHERE visitor = 'v2' ORDER BY question")->fetchAll();
check('accepting cookies adopts today\'s anonymous ratings',
    (int) $db->query("SELECT COUNT(*) FROM quiz_ratings WHERE visitor = 'anon3'")->fetchColumn() === 0
    && count($mine) === 2 && (int) $mine[1]['consent'] === 1);
check('where both rated the same question, the rating under the cookie stays',
    $mine[0]['question'] === 'Other?' && $mine[0]['rating'] === 'up');

$store->recordRating('old', false, $q, 'down', strtotime('2020-01-01 12:00'));
$store->salt('2026-12-03', strtotime('2026-12-03 00:01'));
check('ratings older than the retention period are pruned on a new day',
    (int) $db->query("SELECT COUNT(*) FROM quiz_ratings WHERE visitor = 'old'")->fetchColumn() === 0
    && (int) $db->query('SELECT COUNT(*) FROM quiz_ratings')->fetchColumn() === 2);

echo "Report: quiz ratings\n";
$db = memoryDb();
$store = new Store($db);
$rNow = strtotime('2026-12-05 12:00:00');
$qa = $q;
$qb = ['question' => 'Which socket?', 'lesson' => 'modern-cpus', 'lesson_title' => 'Modern CPUs'] + $q;
$qc = ['question' => 'What is RAM?', 'lesson' => 'ram-technology', 'lesson_title' => 'RAM Technology'] + $q;
foreach (['a1' => 'up', 'a2' => 'up', 'a3' => 'down'] as $visitor => $rating) {
    $store->recordRating($visitor, false, $qa, $rating, $rNow - 3600);
}
foreach (['a1' => 'down', 'a4' => 'down', 'a5' => 'up'] as $visitor => $rating) {
    $store->recordRating($visitor, false, $qb, $rating, $rNow - 1800);
}
$store->recordRating('a1', false, $qc, 'up', $rNow - 60);
$store->recordRating('a9', false, $qc, 'down', strtotime('2026-10-01 12:00'));
$ratings = Report::forRange('7d', $rNow, $db)->ratings();
check('rating totals count the range only', $ratings['up'] === 4 && $ratings['down'] === 3 && $ratings['raters'] === 5);
check('questions are ordered by ratings, then thumbs down, then most recent',
    array_column($ratings['questions'], 'question') === ['Which socket?', 'What does a CPU do?', 'What is RAM?']);
check('each question carries its lesson and counts',
    $ratings['questions'][0] === ['course' => 'comptia-a-plus-core1', 'lesson' => 'modern-cpus', 'lesson_title' => 'Modern CPUs', 'question' => 'Which socket?', 'up' => 1, 'down' => 2]);
check('an empty range has zero ratings', Report::forRange('today', strtotime('2026-11-01 12:00'), $db)->ratings() === ['up' => 0, 'down' => 0, 'raters' => 0, 'questions' => []]);

echo "Report\n";
$db = memoryDb();
$store = new Store($db);
$now = strtotime('2026-12-05 15:30:00');
$n = 0;
// Today: visitor a reads 3 pages (one visit, came from Google), b bounces (direct), c bounces (Reddit).
foreach ([['a', 0, '/blog', 'google.com', 'search', 30_000], ['a', 60, '/blog/x', '', 'direct', 90_000], ['a', 120, '/', '', 'direct', 0],
          ['b', 0, '/blog', '', 'direct', 10_000], ['c', 300, '/projects', 'reddit.com', 'social', 20_000]] as [$who, $offset, $path, $ref, $channel, $ms]) {
    $ts = strtotime('2026-12-05 09:00:00') + $offset;
    $store->recordView($view($k(++$n), $who, $ts, $path, ['referrer' => $ref, 'channel' => $channel, 'device' => $who === 'b' ? 'desktop' : 'mobile']));
    if ($ms > 0) {
        $store->recordLeave($k($n), $ms, 60, $ts + 30);
    }
}
// Yesterday: one direct visit; 10 days ago: one tagged campaign visit from google.ca.
$store->recordView($view($k(++$n), 'd', strtotime('2026-12-04 20:00:00'), '/blog'));
$store->recordView($view($k(++$n), 'e', strtotime('2026-11-25 12:00:00'), '/blog', ['referrer' => 'google.ca', 'channel' => 'campaign', 'utm_source' => 'newsletter', 'utm_campaign' => 'dec']));

$today = Report::forRange('today', $now, $db);
check('"today" covers one day; previous period is yesterday', $today->from === '2026-12-05' && $today->to === '2026-12-05' && $today->prevFrom === '2026-12-04' && $today->prevTo === '2026-12-04');
$week = Report::forRange('7d', $now, $db);
check('"7d" covers today and the six days before', $week->from === '2026-11-29' && $week->prevFrom === '2026-11-22' && $week->prevTo === '2026-11-28');
check('unknown range falls back to 30 days', Report::forRange('bogus', $now, $db)->range === '30d');

$totals = $today->totals($today->from, $today->to);
check('totals: views, visitors, visits', $totals['views'] === 5 && $totals['visitors'] === 3 && $totals['visits'] === 3 && $totals['consent_rate'] === 0.0);
check('bounce rate: 2 of 3 visits had one page', $totals['bounces'] === 2 && abs($totals['bounce_rate'] - 2 / 3) < 1e-9);
check('pages per visit', abs($totals['views_per_visit'] - 5 / 3) < 1e-9);
check('average time on page ignores views that never reported', $totals['avg_ms'] === 37_500);
check('average visit length sums the pages of each visit', $totals['avg_visit_ms'] === (int) round((120_000 + 10_000 + 20_000) / 3));

$series = $today->series();
check('today is broken down by hour, all 24', count($series) === 24 && $series[9]['views'] === 5 && $series[9]['visitors'] === 3 && $series[10]['views'] === 0);
$sofar = $today->series(strtotime('2026-12-05 10:15:00'));
check('hours after now are null, not zero', $sofar[10]['views'] === 0 && $sofar[11]['views'] === null && $sofar[23]['visitors'] === null);
check('"today" is compared with yesterday up to the same time',
    $today->totals('2026-12-04', '2026-12-04', strtotime('2026-12-04 19:00:00'))['views'] === 0
    && $today->totals('2026-12-04', '2026-12-04', strtotime('2026-12-04 21:00:00'))['views'] === 1);
$days = Report::forRange('30d', $now, $db)->series();
check('30 days of zero-filled daily points ending today', count($days) === 30 && end($days)['key'] === '2026-12-05' && end($days)['views'] === 5 && $days[0]['views'] === 0);

$pages = $today->pages();
check('top pages ranked by views, with visitors', $pages[0]['path'] === '/blog' && $pages[0]['views'] === 2 && $pages[0]['visitors'] === 2);
$entries = $today->entries();
$blogEntry = array_values(array_filter($entries, static fn (array $e): bool => $e['path'] === '/blog'))[0];
check('landing pages count visits and bounces', $blogEntry['visits'] === 2 && abs($blogEntry['bounce_rate'] - 0.5) < 1e-9);
check('channels count visits by their first view',
    $today->channels() === [['label' => 'direct', 'value' => 1], ['label' => 'search', 'value' => 1], ['label' => 'social', 'value' => 1]]);
$month = Report::forRange('30d', $now, $db);
check('referrers merge domains under one name', $month->referrers()[0] === ['label' => 'Google', 'value' => 2]);
check('campaigns list utm tags', $month->campaigns() === [['source' => 'newsletter', 'medium' => '', 'campaign' => 'dec', 'visits' => 1]]);
check('device breakdown counts unique visitors', $today->breakdown('device') === [['label' => 'mobile', 'value' => 2], ['label' => 'desktop', 'value' => 1]]);
try {
    $today->breakdown('visitor; DROP TABLE views');
    check('breakdown refuses unknown columns', false);
} catch (InvalidArgumentException) {
    check('breakdown refuses unknown columns', true);
}
check('hours of the day', $today->hours()[9] === 5 && array_sum($today->hours()) === 5);
check('active now = beacons in the last 5 minutes', $today->activeNow(strtotime('2026-12-05 09:06:00')) === 2 && $today->activeNow($now) === 0);
check('since = first day with data', $today->since() === '2026-11-25');
// Consent: visitor "r" accepted cookies and came twice (yesterday and today), "s" accepted and came once.
$store->recordView($view($k(++$n), 'r', strtotime('2026-12-04 08:00:00'), '/', ['consent' => true, 'ip' => '198.51.100.20']));
$store->recordView($view($k(++$n), 'r', strtotime('2026-12-05 08:00:00'), '/blog', ['consent' => true, 'ip' => '198.51.100.20', 'referrer' => 'github.com', 'channel' => 'referral']));
$store->recordView($view($k(++$n), 's', strtotime('2026-12-05 08:30:00'), '/projects', ['consent' => true, 'ip' => '198.51.100.21']));
$store->recordView($view($k(++$n), 's', strtotime('2026-12-05 08:31:00'), '/drone', ['consent' => true, 'ip' => '198.51.100.21']));
$returning = $today->returning('2026-12-05', '2026-12-05');
check('returning visitors: of those with cookies, who had an earlier visit', $returning === ['visitors' => 2, 'returning' => 1, 'rate' => 0.5]);
check('consent rate is the share of visits that accepted cookies', abs($today->totals('2026-12-05', '2026-12-05')['consent_rate'] - 2 / 5) < 1e-9);
$recent = $today->recentVisits();
check('recent visits: newest first, one row per visit', count($recent) === 5 && $recent[0]['ts'] >= $recent[1]['ts']);
$sVisit = array_values(array_filter($recent, static fn (array $v): bool => $v['ip'] === '198.51.100.21'))[0];
$rVisit = array_values(array_filter($recent, static fn (array $v): bool => $v['ip'] === '198.51.100.20'))[0];
check('recent visits list the pages in order', array_column($sVisit['pages'], 'path') === ['/projects', '/drone']);
check('recent visits mark new and returning visitors with cookies', $sVisit['returning'] === false && $rVisit['returning'] === true && $rVisit['referrer'] === 'github.com');
$anonVisit = array_values(array_filter($recent, static fn (array $v): bool => !$v['consent']))[0];
check('anonymous visits show no IP and are never "returning"', $anonVisit['ip'] === null && $anonVisit['returning'] === false);

$dash = $week->dashboard($now);
check('dashboard bundles every section', array_diff(['totals', 'previous', 'returning', 'previous_returning', 'recent', 'series', 'pages', 'entries', 'channels', 'referrers', 'countries', 'devices', 'browsers', 'systems', 'languages', 'hours', 'campaigns', 'ratings'], array_keys($dash)) === []);
check('previous period totals for comparison', $dash['previous']['views'] === 1);

echo "IP labels and exclusions\n";
check('IP addresses are validated and put in canonical form',
    IpLabels::normalize(' 198.51.100.20 ') === '198.51.100.20' && IpLabels::normalize('2001:DB8:0:0::1') === '2001:db8::1'
    && IpLabels::normalize('198.51.100.300') === null && IpLabels::normalize('not an ip') === null && IpLabels::normalize('') === null);
check('labels lose control characters and are capped', IpLabels::cleanLabel(" Home\nlaptop ") === 'Home laptop' && mb_strlen(IpLabels::cleanLabel(str_repeat('x', 200))) === IpLabels::MAX_LABEL);
$labels = new IpLabels($db);
$before = $today->totals('2026-12-05', '2026-12-05');
$labels->save('198.51.100.20', 'Home', false, $now);
$labelled = array_values(array_filter($today->recentVisits(), static fn (array $v): bool => $v['ip'] === '198.51.100.20'))[0];
check('a label shows on recent visits and changes no count', $labelled['ip_label'] === 'Home' && $today->totals('2026-12-05', '2026-12-05') === $before);
check('unlabelled visits have no label', $sVisit['ip_label'] === null && $anonVisit['ip_label'] === null);
$labels->save('198.51.100.21', '', true, $now);
$hidden = $today->totals('2026-12-05', '2026-12-05');
check('an excluded IP is left out of the totals', $hidden['views'] === $before['views'] - 2 && $hidden['visitors'] === $before['visitors'] - 1 && $hidden['visits'] === $before['visits'] - 1);
check('and out of recent visits, pages and breakdowns',
    array_filter($today->recentVisits(), static fn (array $v): bool => $v['ip'] === '198.51.100.21') === []
    && array_filter($today->pages(), static fn (array $p): bool => $p['path'] === '/drone') === []
    && $today->returning('2026-12-05', '2026-12-05')['visitors'] === 1);
check('the list shows labels first, with stored views', array_map(static fn (array $e): array => [$e['ip'], $e['label'], $e['excluded'], $e['views']], $labels->all())
    === [['198.51.100.20', 'Home', false, 2], ['198.51.100.21', '', true, 2]]);
check('isExcluded matches any spelling of the address', $labels->isExcluded('198.51.100.21') && !$labels->isExcluded('198.51.100.20') && !$labels->isExcluded('bogus'));
$labels->save('198.51.100.21', '', false, $now);
check('no label and no exclusion removes the entry, and the views count again',
    $labels->find('198.51.100.21') === null && $today->totals('2026-12-05', '2026-12-05') === $before);
check('delete removes a label', $labels->delete('198.51.100.20') && !$labels->delete('198.51.100.20') && $labels->all() === []);
try {
    $labels->save('nope', 'x', true, $now);
    check('saving something that is not an IP is refused', false);
} catch (InvalidArgumentException) {
    check('saving something that is not an IP is refused', true);
}

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
