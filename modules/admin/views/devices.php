<?php
declare(strict_types=1);

/**
 * @var list<array<string, mixed>> $devices
 * @var int|null                   $currentId device behind this browser's cookie
 * @var string                     $done
 */
$when = static fn (int $t): string => date('Y-m-d H:i', $t);
?>
<section class="admin-dashboard">
    <div class="admin-toolbar">
        <div>
            <p class="eyebrow">Admin</p>
            <h1 class="page-title">Remembered devices</h1>
        </div>
        <?= Core\View::render('admin', '_nav', ['active' => 'devices']) ?>
    </div>

    <?php if ($done === 'forgot' || $done === 'all'): ?>
        <div class="alert alert-success" role="status"><?= $done === 'all' ? 'All devices forgotten, and every other browser is signed out.' : 'Device forgotten.' ?></div>
    <?php endif; ?>

    <div class="card">
        <p class="muted">These browsers stay signed in to the admin portal for <?= (int) Modules\Admin\Devices::DAYS ?> days
            from the day they were remembered, even after a normal session times out. Forget any you don't recognise
            or no longer use.</p>
        <?php if ($devices === []): ?>
            <p>No remembered devices. Tick "Remember this device" when you sign in to add one.</p>
        <?php else: ?>
            <div class="admin-table-wrap">
                <table class="admin-table">
                    <thead>
                        <tr><th>Device</th><th>Remembered</th><th>Last used</th><th>Expires</th><th>IP</th><th></th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($devices as $d): ?>
                            <tr>
                                <td><?= e($d['label']) ?><?= (int) $d['device_id'] === $currentId ? ' <strong>(this device)</strong>' : '' ?></td>
                                <td><?= e($when((int) $d['created_at'])) ?></td>
                                <td><?= e($when((int) $d['last_used_at'])) ?></td>
                                <td><?= e($when((int) $d['expires_at'])) ?></td>
                                <td><?= e($d['ip']) ?></td>
                                <td>
                                    <form method="post" action="<?= e(url('/admin/devices/' . (int) $d['device_id'] . '/forget')) ?>">
                                        <?= csrf_field() ?>
                                        <button type="submit" class="btn btn-secondary">Forget</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
        <form method="post" action="<?= e(url('/admin/devices/forget-all')) ?>" class="admin-forget-all">
            <?= csrf_field() ?>
            <button type="submit" class="btn btn-secondary">Forget all devices and sign out everywhere else</button>
        </form>
    </div>
</section>
