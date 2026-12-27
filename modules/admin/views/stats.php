<?php
declare(strict_types=1);

use Modules\Admin\StatsView as V;
use Modules\Analytics\Countries;
use Modules\Analytics\Report;
use Modules\Analytics\Source;

/**
 * Visitor stats block on the dashboard.
 *
 * @var array $s  Modules\Analytics\Report::dashboard()
 */

$t = $s['totals'];
$p = $s['previous'];
$r = $s['returning'];
$qr = $s['ratings'] ?? ['up' => 0, 'down' => 0, 'raters' => 0, 'questions' => []];
$hourly = $s['from'] === $s['to'];
$rangeLabel = Report::RANGES[$s['range']];
$fmtDay = static fn (string $day): string => (new DateTimeImmutable($day))->format('M j, Y');

$channels = ['direct' => 'Direct', 'search' => 'Search engines', 'social' => 'Social media', 'ai' => 'AI assistants', 'referral' => 'Other sites', 'campaign' => 'Campaigns'];
$devices = ['desktop' => 'Desktop', 'mobile' => 'Mobile', 'tablet' => 'Tablet'];
$languages = ['en' => 'English', 'fr' => 'French', 'es' => 'Spanish', 'de' => 'German', 'pt' => 'Portuguese', 'it' => 'Italian', 'nl' => 'Dutch',
    'ja' => 'Japanese', 'zh' => 'Chinese', 'ko' => 'Korean', 'ru' => 'Russian', 'ar' => 'Arabic', 'hi' => 'Hindi', 'pl' => 'Polish',
    'sv' => 'Swedish', 'tr' => 'Turkish', 'uk' => 'Ukrainian', 'vi' => 'Vietnamese', 'id' => 'Indonesian', 'fa' => 'Persian'];

/**
 * A ranked list with a thin bar per row. $share is the whole the percentages are of.
 *
 * @param list<array{label: string, value: int}> $rows
 */
$list = static function (array $rows, int $share, string $tone, callable $name): string {
    if ($rows === []) {
        return '<p class="muted">No data in this range.</p>';
    }
    $max = max(1, max(array_column($rows, 'value')));
    $html = '<ol class="bar-list bar-list--' . e($tone) . '">';
    foreach ($rows as $row) {
        $html .= '<li><span class="bar-list-label">' . $name($row['label']) . '</span>'
            . '<span class="bar-list-value">' . e(V::count($row['value']))
            . ($share > 0 ? ' <small>' . e(V::percent($row['value'] / $share)) . '</small>' : '') . '</span>'
            . '<span class="bar-list-bar" style="width: ' . round($row['value'] / $max * 100, 1) . '%"></span></li>';
    }

    return $html . '</ol>';
};

$tiles = [
    ['Unique visitors', V::count($t['visitors']), V::delta($t['visitors'], $p['visitors']), null],
    ['Pageviews', V::count($t['views']), V::delta($t['views'], $p['views']), null],
    ['Visits', V::count($t['visits']), V::delta($t['visits'], $p['visits']), 'Sessions, 30 min apart'],
    ['Returning visitors', V::percent($r['rate']), V::delta($r['rate'], $s['previous_returning']['rate']),
        $r['visitors'] > 0 ? 'Of ' . V::count($r['visitors']) . ' with cookies' : 'Needs visitors who accept cookies'],
    ['Pages per visit', $t['views_per_visit'] === null ? '–' : number_format($t['views_per_visit'], 1), V::delta($t['views_per_visit'], $p['views_per_visit']), null],
    ['Bounce rate', V::percent($t['bounce_rate']), V::delta($t['bounce_rate'], $p['bounce_rate'], false), 'Visits with one page'],
    ['Avg. time on page', V::duration($t['avg_ms']), V::delta($t['avg_ms'], $p['avg_ms']), 'Visible and in use'],
    ['Avg. visit length', V::duration($t['avg_visit_ms']), V::delta($t['avg_visit_ms'], $p['avg_visit_ms']), null],
];
$sourceLabel = static function (array $visit) use ($channels): string {
    if ($visit['channel'] === 'campaign' && $visit['utm_source'] !== '') {
        return 'Campaign: ' . $visit['utm_source'];
    }

    return $visit['referrer'] !== '' ? Source::name($visit['referrer']) : ($channels[$visit['channel']] ?? $visit['channel']);
};
$when = static function (int $ts): string {
    $day = date('Y-m-d', $ts);

    return ($day === date('Y-m-d') ? 'Today' : ($day === date('Y-m-d', strtotime('-1 day')) ? 'Yesterday' : date('M j', $ts))) . ', ' . date('g:i A', $ts);
};
?>
<section class="stats" aria-labelledby="stats-title">
    <div class="stats-head">
        <div>
            <h2 id="stats-title">Visitors</h2>
            <p class="muted">
                <?= e($hourly ? 'Today, ' . $fmtDay($s['to']) : $fmtDay($s['from']) . ' – ' . $fmtDay($s['to'])) ?>
                <?php if ($s['since'] !== null): ?> · counting since <?= e($fmtDay($s['since'])) ?><?php endif; ?>
                <?php if ($t['consent_rate'] !== null): ?> · <?= e(V::percent($t['consent_rate'])) ?> of visits accepted cookies<?php endif; ?>
            </p>
        </div>
        <p class="stats-live"><span class="stats-live-dot" aria-hidden="true"></span><strong><?= e(V::count($s['active'])) ?></strong> active in the last 5 minutes</p>
    </div>

    <nav class="stats-ranges" aria-label="Date range">
        <?php foreach (Report::RANGES as $key => $label): ?>
            <a href="<?= e(url('/admin?range=' . $key)) ?>"<?= $key === $s['range'] ? ' aria-current="page"' : '' ?>><?= e($label) ?></a>
        <?php endforeach; ?>
    </nav>

    <?php if ($s['since'] === null): ?>
        <div class="card stats-empty">
            <h3>No visits recorded yet</h3>
            <p>Counting starts as soon as this version of the site is live. Visits while you're signed in here aren't counted.</p>
        </div>
    <?php endif; ?>

    <div class="stat-tiles">
        <?php foreach ($tiles as [$label, $value, $delta, $hint]): ?>
            <div class="stat-tile">
                <span class="stat-label"><?= e($label) ?></span>
                <span class="stat-value"><?= e($value) ?></span>
                <?php if ($delta !== null): ?>
                    <span class="stat-delta <?= $delta['good'] ? 'is-good' : 'is-bad' ?>">
                        <span aria-hidden="true"><?= $delta['up'] ? '▲' : '▼' ?></span> <?= e($delta['text']) ?>
                        <span class="muted"><?= e($hourly ? 'vs yesterday at this time' : 'vs previous ' . strtolower($rangeLabel)) ?></span>
                    </span>
                <?php elseif ($hint !== null): ?>
                    <span class="stat-hint muted"><?= e($hint) ?></span>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    </div>

    <div class="card stats-card">
        <h3><?= e($hourly ? 'Today by hour' : 'Visitors and pageviews') ?></h3>
        <?= V::trafficChart($s['series'], $hourly) ?>
        <details class="stats-table">
            <summary>Show as a table</summary>
            <div class="admin-table-wrap">
                <table class="admin-table">
                    <thead><tr><th><?= $hourly ? 'Hour' : 'Day' ?></th><th class="num">Visitors</th><th class="num">Pageviews</th></tr></thead>
                    <tbody>
                        <?php foreach (array_reverse($s['series']) as $row): if ($row['views'] === null) { continue; } ?>
                            <tr>
                                <td><?= e($hourly ? sprintf('%02d:00', (int) $row['key']) : (new DateTimeImmutable($row['key']))->format('D, M j')) ?></td>
                                <td class="num"><?= e(number_format($row['visitors'])) ?></td>
                                <td class="num"><?= e(number_format($row['views'])) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </details>
    </div>

    <div class="card stats-card">
        <h3>Top pages</h3>
        <?php if ($s['pages'] === []): ?>
            <p class="muted">No data in this range.</p>
        <?php else: $maxViews = max(array_column($s['pages'], 'views')); ?>
            <div class="admin-table-wrap">
                <table class="admin-table stats-pages">
                    <thead>
                        <tr><th>Page</th><th class="num">Views</th><th class="num">Visitors</th><th class="num">Avg. time</th><th class="num" title="How far down the page people scrolled, on average">Scrolled</th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($s['pages'] as $page): ?>
                            <tr>
                                <td class="stats-page">
                                    <a href="<?= e($page['path']) ?>" target="_blank" rel="noopener"><?= e($page['title'] ?? $page['path']) ?></a>
                                    <?php if ($page['title'] !== null): ?><small><?= e($page['path']) ?></small><?php endif; ?>
                                    <span class="bar-list-bar" style="width: <?= round($page['views'] / max(1, $maxViews) * 100, 1) ?>%"></span>
                                </td>
                                <td class="num"><?= e(V::count($page['views'])) ?></td>
                                <td class="num"><?= e(V::count($page['visitors'])) ?></td>
                                <td class="num"><?= e(V::duration($page['avg_ms'])) ?></td>
                                <td class="num"><?= $page['avg_scroll'] === null ? '–' : e($page['avg_scroll'] . '%') ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <div class="card stats-card">
        <h3>Recent visits</h3>
        <p class="muted">The latest <?= count($s['recent']) ?> visits in this range. IP addresses are kept only for visitors who accepted cookies. <a href="<?= e(url('/admin/ips')) ?>">Label or exclude IPs</a></p>
        <?php if ($s['recent'] === []): ?>
            <p class="muted">No visits in this range.</p>
        <?php else: ?>
            <div class="admin-table-wrap">
                <table class="admin-table stats-visits">
                    <thead><tr><th>When</th><th>Visitor</th><th>Location</th><th>Device</th><th>Came from</th><th>Pages viewed</th><th class="num">Time</th></tr></thead>
                    <tbody>
                        <?php foreach ($s['recent'] as $visit): ?>
                            <tr>
                                <td class="stats-when"><?= e($when($visit['ts'])) ?></td>
                                <td>
                                    <?php if ($visit['consent']): ?>
                                        <span class="visit-badge <?= $visit['returning'] ? 'is-returning' : 'is-new' ?>"><?= $visit['returning'] ? 'Returning' : 'New' ?></span>
                                        <?php if ($visit['ip_label'] !== null): ?><small class="stats-ip-label"><?= e($visit['ip_label']) ?></small><?php endif; ?>
                                        <?php if ($visit['ip'] === null): ?>
                                            <small class="stats-ip">IP cleared</small>
                                        <?php else: ?>
                                            <small class="stats-ip"><?= e($visit['ip']) ?>
                                                <a href="<?= e(url('/admin/ips?ip=' . rawurlencode($visit['ip']))) ?>" title="Label or exclude this IP"><?= $visit['ip_label'] === null ? 'Label' : 'Edit' ?></a></small>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="visit-badge is-anonymous">No cookies</span>
                                    <?php endif; ?>
                                </td>
                                <td><?= e(trim(Countries::flag($visit['country']) . ' ' . Countries::name($visit['country']))) ?></td>
                                <td><?= e($devices[$visit['device']] ?? 'Unknown') ?><small><?= e(($visit['os'] ?: 'Unknown') . ' · ' . ($visit['browser'] ?: 'Unknown')) ?></small></td>
                                <td><?= e($sourceLabel($visit)) ?></td>
                                <td class="stats-journey">
                                    <?php $first = $visit['pages'][0] ?? null; ?>
                                    <?php if (count($visit['pages']) <= 1): ?>
                                        <?= e($first['title'] ?? $first['path'] ?? '–') ?>
                                    <?php else: ?>
                                        <details>
                                            <summary><?= e($first['title'] ?? $first['path']) ?> <span class="muted">+<?= count($visit['pages']) - 1 ?> more</span></summary>
                                            <ol>
                                                <?php foreach ($visit['pages'] as $page): ?>
                                                    <li><?= e($page['title'] ?? $page['path']) ?> <span class="muted"><?= e(V::duration($page['engaged_ms'] > 0 ? $page['engaged_ms'] : null)) ?></span></li>
                                                <?php endforeach; ?>
                                            </ol>
                                        </details>
                                    <?php endif; ?>
                                </td>
                                <td class="num"><?= e(V::duration($visit['duration_ms'] > 0 ? $visit['duration_ms'] : null)) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <div class="stats-grid">
        <div class="card stats-card">
            <h3>Where visits come from</h3>
            <?= $list($s['channels'], $t['visits'], 'views', static fn (string $c): string => e($channels[$c] ?? $c)) ?>
            <h4>Referring sites</h4>
            <?= $list($s['referrers'], $t['visits'], 'views', static fn (string $r): string => e($r)) ?>
        </div>

        <div class="card stats-card">
            <h3>Landing pages</h3>
            <?php if ($s['entries'] === []): ?>
                <p class="muted">No data in this range.</p>
            <?php else: ?>
                <div class="admin-table-wrap">
                    <table class="admin-table">
                        <thead><tr><th>First page of a visit</th><th class="num">Visits</th><th class="num">Bounce</th></tr></thead>
                        <tbody>
                            <?php foreach ($s['entries'] as $entry): ?>
                                <tr>
                                    <td class="stats-page"><?= e($entry['title'] ?? $entry['path']) ?><?php if ($entry['title'] !== null): ?><small><?= e($entry['path']) ?></small><?php endif; ?></td>
                                    <td class="num"><?= e(V::count($entry['visits'])) ?></td>
                                    <td class="num"><?= e(V::percent($entry['bounce_rate'])) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>

        <div class="card stats-card">
            <h3>Countries</h3>
            <?= $list($s['countries'], $t['visitors'], 'visitors', static fn (string $c): string => e(trim(Countries::flag($c) . ' ' . Countries::name($c)))) ?>
        </div>

        <div class="card stats-card">
            <h3>Devices</h3>
            <?= $list($s['devices'], $t['visitors'], 'visitors', static fn (string $d): string => e($devices[$d] ?? 'Unknown')) ?>
            <h4>Browsers</h4>
            <?= $list($s['browsers'], $t['visitors'], 'visitors', static fn (string $b): string => e($b !== '' ? $b : 'Unknown')) ?>
            <h4>Operating systems</h4>
            <?= $list($s['systems'], $t['visitors'], 'visitors', static fn (string $o): string => e($o !== '' ? $o : 'Unknown')) ?>
        </div>

        <div class="card stats-card">
            <h3>Time of day</h3>
            <p class="muted">Pageviews by hour, <?= e((new DateTimeImmutable())->format('T')) ?> (the site's timezone).</p>
            <?= V::hoursChart($s['hours']) ?>
        </div>

        <div class="card stats-card">
            <h3>Languages</h3>
            <?= $list($s['languages'], $t['visitors'], 'visitors', static fn (string $l): string => e($languages[$l] ?? ($l !== '' ? strtoupper($l) : 'Unknown'))) ?>
        </div>

        <?php if ($s['campaigns'] !== []): ?>
            <div class="card stats-card stats-wide">
                <h3>Campaigns</h3>
                <p class="muted">Visits from links tagged with <code>?utm_source=…&amp;utm_medium=…&amp;utm_campaign=…</code></p>
                <div class="admin-table-wrap">
                    <table class="admin-table">
                        <thead><tr><th>Source</th><th>Medium</th><th>Campaign</th><th class="num">Visits</th></tr></thead>
                        <tbody>
                            <?php foreach ($s['campaigns'] as $c): ?>
                                <tr><td><?= e($c['source'] ?: '–') ?></td><td><?= e($c['medium'] ?: '–') ?></td><td><?= e($c['campaign'] ?: '–') ?></td><td class="num"><?= e(V::count($c['visits'])) ?></td></tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        <?php endif; ?>
    </div>

    <div class="card stats-card">
        <h3>Quiz ratings</h3>
        <p class="muted">
            Thumbs up and down on <a href="<?= e(url('/quiz')) ?>" target="_blank" rel="noopener">quiz</a> questions whose latest change is in this range. The full questions are under <a href="<?= e(url('/admin/questions')) ?>">Quiz questions</a>.
            <?php if ($qr['up'] + $qr['down'] > 0): ?>
                <?= e(V::count($qr['up'])) ?> up, <?= e(V::count($qr['down'])) ?> down, from <?= e(V::count($qr['raters'])) ?> <?= $qr['raters'] === 1 ? 'visitor' : 'visitors' ?>.
            <?php endif; ?>
        </p>
        <?php if ($qr['questions'] === []): ?>
            <p class="muted">No ratings in this range.</p>
        <?php else: ?>
            <div class="admin-table-wrap">
                <table class="admin-table stats-pages">
                    <thead><tr><th>Question</th><th class="num"><span aria-hidden="true">👍</span> Up</th><th class="num"><span aria-hidden="true">👎</span> Down</th></tr></thead>
                    <tbody>
                        <?php foreach ($qr['questions'] as $rated): ?>
                            <tr>
                                <td class="stats-page">
                                    <?= e($rated['question']) ?>
                                    <small><a href="<?= e(url('/quiz/' . $rated['course'] . '/' . $rated['lesson'])) ?>" target="_blank" rel="noopener"><?= e($rated['lesson_title']) ?></a></small>
                                </td>
                                <td class="num"><?= e(V::count($rated['up'])) ?></td>
                                <td class="num"><?= e(V::count($rated['down'])) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <details class="card stats-about">
        <summary>How these numbers are counted</summary>
        <ul>
            <li><strong>First-party, no third parties.</strong> A small script on each page reports the page, the referring site and how long the page was in use. Visitors choose in the cookie banner what else is kept (see the <a href="<?= e(url('/privacy')) ?>">privacy policy</a>).</li>
            <li><strong>Visitors who accept cookies</strong> get a visitor cookie for 13 months, so they count once however often they come, and can be told apart as new or returning. Their IP address and user agent are kept for 13 months.</li>
            <li><strong>Visitors who reject or ignore the banner</strong> are still counted, by a hash of their IP address and browser mixed with a random key that is replaced every day. No IP is stored, and they count once per day: in a multi-day range, someone who came on three days counts three times.</li>
            <li><strong>A visit</strong> is a run of pageviews with no gap over 30 minutes. A bounce is a visit with one pageview.</li>
            <li><strong>Time on page</strong> counts while the tab is visible, pausing after 2 minutes without a scroll, click, key press or touch.</li>
            <li><strong>Quiz ratings</strong> keep each visitor's latest thumbs up or down per question (removing a rating removes it), and only for questions the quiz actually served that visitor. Visitors without cookies count once per day, as above.</li>
            <li><strong>Not counted:</strong> bots and crawlers, browsers with JavaScript off or a blocker that blocks the script, error pages, admin pages, you while you're signed in here, and <a href="<?= e(url('/admin/ips')) ?>">IP addresses you exclude</a>.</li>
            <li>Countries come from Cloudflare. Raw data is kept for <?= e((string) Modules\Analytics\Store::RETAIN_DAYS) ?> days.</li>
        </ul>
        <p class="stats-exclude">
            <span data-exclude-status></span>
            <button type="button" class="btn btn-secondary" data-exclude-stats hidden></button>
        </p>
    </details>
</section>
