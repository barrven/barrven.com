<?php
declare(strict_types=1);

/**
 * @var list<array<string, mixed>> $items    newest donations
 * @var int                        $matches  rows matching the filter
 * @var array<string, mixed>       $summary  Modules\Donate\Store::summary()
 * @var string                     $status   current status filter ('' = any)
 * @var string                     $mode     current mode filter ('' = any)
 */

/** "$5.00 CAD" from cents and a currency code. */
$money = static fn (int $cents, string $currency): string => '$' . number_format($cents / 100, 2) . ' ' . strtoupper($currency);

/** One line per currency, or a dash when there is nothing yet. */
$totals = static function (array $rows, callable $money, string $suffix = ''): string {
    if ($rows === []) {
        return '—';
    }

    return implode(' · ', array_map(static fn (array $r): string => $money($r['total'], $r['currency']) . $suffix, $rows));
};

$gifts = static fn (array $rows): int => array_sum(array_column($rows, 'gifts'));
$statusLabels = ['pending' => 'Pending', 'completed' => 'Completed', 'expired' => 'Expired', 'failed' => 'Failed'];
$modeLabels = ['payment' => 'One time', 'subscription' => 'Monthly'];
?>
<section class="admin-dashboard">
    <div class="admin-toolbar">
        <div>
            <p class="eyebrow">Admin</p>
            <h1 class="page-title">Donations</h1>
        </div>
        <?= Core\View::render('admin', '_nav', ['active' => 'donations']) ?>
    </div>

    <div class="stat-tiles">
        <div class="stat-tile">
            <span class="stat-label">Received</span>
            <span class="stat-value"><?= e($totals($summary['received'], $money)) ?></span>
            <span class="stat-hint muted"><?= (int) $gifts($summary['received']) ?> completed</span>
        </div>
        <div class="stat-tile">
            <span class="stat-label">Active monthly gifts</span>
            <span class="stat-value"><?= (int) $gifts($summary['monthly']) ?></span>
            <span class="stat-hint muted"><?= e($totals($summary['monthly'], $money, ' / month')) ?></span>
        </div>
        <div class="stat-tile">
            <span class="stat-label">Pending</span>
            <span class="stat-value"><?= (int) $summary['byStatus']['pending'] ?></span>
            <span class="stat-hint muted">started, not paid (yet)</span>
        </div>
        <div class="stat-tile">
            <span class="stat-label">Expired or failed</span>
            <span class="stat-value"><?= (int) ($summary['byStatus']['expired'] + $summary['byStatus']['failed']) ?></span>
            <span class="stat-hint muted">nothing was charged</span>
        </div>
    </div>

    <div class="card">
        <form method="get" action="<?= e(url('/admin/donations')) ?>" class="admin-search">
            <label class="muted">Stripe is the record of truth. Refunds and cancellations happen in the Stripe Dashboard.</label>
            <select class="input" name="status" aria-label="Status">
                <option value="">Any status</option>
                <?php foreach ($statusLabels as $value => $label): ?>
                    <option value="<?= e($value) ?>"<?= $value === $status ? ' selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
            <select class="input" name="mode" aria-label="Type">
                <option value="">One time and monthly</option>
                <?php foreach ($modeLabels as $value => $label): ?>
                    <option value="<?= e($value) ?>"<?= $value === $mode ? ' selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
            <button type="submit" class="btn btn-secondary">Filter</button>
        </form>

        <?php if ($items === []): ?>
            <p class="muted">No donations<?= $status !== '' || $mode !== '' ? ' match' : ' yet' ?>.</p>
        <?php else: ?>
            <div class="admin-table-wrap">
                <table class="admin-table">
                    <thead>
                        <tr><th>Started</th><th class="num">Amount</th><th>Type</th><th>Status</th><th>Subscription</th><th>Stripe session</th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($items as $d): ?>
                            <tr>
                                <td><?= e(date('Y-m-d H:i', (int) $d['created_at'])) ?></td>
                                <td class="num"><?= e($money((int) $d['amount'], (string) $d['currency'])) ?></td>
                                <td><?= e($modeLabels[$d['mode']] ?? (string) $d['mode']) ?></td>
                                <td><?= e($statusLabels[$d['status']] ?? (string) $d['status']) ?></td>
                                <td><?= $d['mode'] === 'subscription' ? e((string) ($d['subscription_status'] ?? '—')) : '<span class="muted">—</span>' ?></td>
                                <td><?php if ($d['session_id'] !== null): ?><code title="<?= e((string) $d['session_id']) ?>">…<?= e(substr((string) $d['session_id'], -10)) ?></code><?php else: ?><span class="muted">—</span><?php endif; ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php if ($matches > count($items)): ?>
                <p class="muted">Showing the newest <?= count($items) ?> of <?= (int) $matches ?>. Filter to narrow.</p>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</section>
