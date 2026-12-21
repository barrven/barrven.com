<?php
declare(strict_types=1);

use Modules\Analytics\IpLabels;

/**
 * @var list<array{ip: string, label: string, excluded: bool, updated_at: int, views: int, last_seen: ?int}> $entries
 * @var array{ip: string, label: string, excluded: bool, exists: bool} $form
 * @var string|null $yourIp this browser's IP address as the site sees it
 * @var string      $done
 */
$messages = ['saved' => 'Saved.', 'removed' => 'Label removed. That IP counts in the stats again.'];
$when = static fn (?int $t): string => $t === null ? '–' : date('Y-m-d H:i', $t);
?>
<section class="admin-dashboard">
    <div class="admin-toolbar">
        <div>
            <p class="eyebrow">Admin</p>
            <h1 class="page-title">Visitor IPs</h1>
        </div>
        <?= Core\View::render('admin', '_nav', ['active' => 'ips']) ?>
    </div>

    <?php if (isset($messages[$done])): ?>
        <div class="alert alert-success" role="status"><?= e($messages[$done]) ?></div>
    <?php endif; ?>

    <div class="card">
        <h2><?= $form['exists'] ? 'Edit ' . e($form['ip']) : 'Label an IP address' ?></h2>
        <p class="muted">A label shows next to the IP in the dashboard's recent visits. An excluded IP is left out of
            every number: its new views aren't recorded at all (also for visitors without cookies, whose IP is never stored),
            and views already stored with it are hidden until you remove the exclusion.</p>
        <form method="post" action="<?= e(url('/admin/ips')) ?>" class="admin-ip-form">
            <?= csrf_field() ?>
            <div class="field">
                <label for="ip">IP address</label>
                <input class="input" type="text" id="ip" name="ip" value="<?= e($form['ip']) ?>" required maxlength="45"
                       autocomplete="off" spellcheck="false" inputmode="text" placeholder="203.0.113.7 or 2001:db8::1">
            </div>
            <div class="field">
                <label for="label">Label <span class="muted">(optional)</span></label>
                <input class="input" type="text" id="label" name="label" value="<?= e($form['label']) ?>" maxlength="<?= IpLabels::MAX_LABEL ?>" placeholder="Home, work, my phone…">
            </div>
            <label class="admin-ip-exclude">
                <input type="checkbox" name="excluded" value="1"<?= $form['excluded'] ? ' checked' : '' ?>>
                Exclude from the statistics
            </label>
            <button type="submit" class="btn">Save</button>
        </form>
        <?php if ($yourIp !== null): ?>
            <p class="muted admin-ip-yours">This browser's IP address is <strong class="stats-ip"><?= e($yourIp) ?></strong>.
                <a href="<?= e(url('/admin/ips?ip=' . rawurlencode($yourIp))) ?>">Use it</a></p>
        <?php endif; ?>
    </div>

    <div class="card">
        <h2>Labelled and excluded IPs</h2>
        <?php if ($entries === []): ?>
            <p class="muted">None yet. You can also start from an IP in the dashboard's recent visits.</p>
        <?php else: ?>
            <div class="admin-table-wrap">
                <table class="admin-table">
                    <thead>
                        <tr><th>IP</th><th>Label</th><th>Stats</th><th class="num">Stored views</th><th>Last seen</th><th></th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($entries as $entry): ?>
                            <tr>
                                <td class="stats-ip"><?= e($entry['ip']) ?></td>
                                <td><?= $entry['label'] === '' ? '<span class="muted">–</span>' : e($entry['label']) ?></td>
                                <td><?= $entry['excluded'] ? '<span class="visit-badge is-anonymous">Excluded</span>' : 'Counted' ?></td>
                                <td class="num"><?= (int) $entry['views'] ?></td>
                                <td><?= e($when($entry['last_seen'])) ?></td>
                                <td class="admin-actions">
                                    <a class="btn btn-secondary" href="<?= e(url('/admin/ips?ip=' . rawurlencode($entry['ip']))) ?>">Edit</a>
                                    <form method="post" action="<?= e(url('/admin/ips/delete')) ?>">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="ip" value="<?= e($entry['ip']) ?>">
                                        <button type="submit" class="btn btn-secondary">Remove</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <p class="muted">Stored views are only those from visitors who accepted cookies, kept for 13 months.</p>
        <?php endif; ?>
    </div>
</section>
