<?php
declare(strict_types=1);

/**
 * @var array      $admin     the signed-in admin's row
 * @var array|null $stats     Modules\Analytics\Report::dashboard(), null if unavailable
 * @var array      $activity  recent admin_audit rows
 */
?>
<section class="admin-dashboard">
    <div class="admin-toolbar">
        <div>
            <p class="eyebrow">Admin</p>
            <h1 class="page-title">Welcome, <?= e($admin['username']) ?></h1>
        </div>
        <?= Core\View::render('admin', '_nav', ['active' => 'dashboard']) ?>
        <form method="post" action="<?= e(url('/admin/logout')) ?>">
            <?= csrf_field() ?>
            <button type="submit" class="btn btn-secondary">Sign out</button>
        </form>
    </div>

    <?php if ($stats === null): ?>
        <div class="alert alert-error">Visitor stats couldn't be loaded. The error is in storage/logs/admin.log.</div>
    <?php else: ?>
        <?= Core\View::render('admin', 'stats', ['s' => $stats]) ?>
    <?php endif; ?>

    <div class="card">
        <h2>Recent activity</h2>
        <?php if ($activity === []): ?>
            <p class="muted">Nothing yet.</p>
        <?php else: ?>
            <div class="admin-table-wrap">
                <table class="admin-table">
                    <thead>
                        <tr><th>When</th><th>Who</th><th>Event</th><th>IP</th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($activity as $row): ?>
                            <tr>
                                <td><?= e(date('Y-m-d H:i', (int) $row['created_at'])) ?></td>
                                <td><?= e($row['username']) ?></td>
                                <td><?= e($row['action']) ?><?= $row['target'] !== '' ? ' · ' . e($row['target']) : '' ?></td>
                                <td><?= e($row['ip']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</section>
