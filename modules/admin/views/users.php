<?php
declare(strict_types=1);

/**
 * @var list<array<string, mixed>> $users
 * @var int                        $total all accounts, not just the matches
 * @var string                     $q
 * @var string                     $done
 */
$messages = ['unlock' => 'Account unlocked.', 'signout' => 'Signed out of every browser.'];
?>
<section class="admin-dashboard">
    <div class="admin-toolbar">
        <div>
            <p class="eyebrow">Admin</p>
            <h1 class="page-title">Site accounts</h1>
        </div>
        <?= Core\View::render('admin', '_nav', ['active' => 'users']) ?>
    </div>

    <?php if (isset($messages[$done])): ?>
        <div class="alert alert-success" role="status"><?= e($messages[$done]) ?></div>
    <?php endif; ?>

    <div class="card">
        <form method="get" action="<?= e(url('/admin/users')) ?>" class="admin-search">
            <label for="q" class="muted"><?= (int) $total ?> accounts. Search by username or email.</label>
            <input class="input" type="search" id="q" name="q" value="<?= e($q) ?>" maxlength="100">
            <button type="submit" class="btn btn-secondary">Search</button>
        </form>

        <?php if ($users === []): ?>
            <p class="muted">No accounts match.</p>
        <?php else: ?>
            <div class="admin-table-wrap">
                <table class="admin-table">
                    <thead>
                        <tr><th>Username</th><th>Email</th><th>Status</th><th>Created</th><th></th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($users as $u): ?>
                            <?php
                            $locked = (int) $u['locked_until'] > time();
                            $status = (int) $u['legacy'] === 1 ? 'Legacy (no password)'
                                : ($locked ? 'Locked until ' . date('H:i', (int) $u['locked_until'])
                                : ($u['email_verified_at'] === null ? 'Email not verified' : 'Active'));
                            ?>
                            <tr>
                                <td><?= e($u['username']) ?></td>
                                <td><?= e($u['email'] ?? '–') ?></td>
                                <td><?= e($status) ?></td>
                                <td><?= e(substr((string) $u['created_at'], 0, 10)) ?></td>
                                <td class="admin-actions">
                                    <?php if ($locked || (int) $u['failed_logins'] > 0): ?>
                                        <form method="post" action="<?= e(url('/admin/users/' . (int) $u['user_id'] . '/unlock')) ?>">
                                            <?= csrf_field() ?>
                                            <button type="submit" class="btn btn-secondary">Unlock</button>
                                        </form>
                                    <?php endif; ?>
                                    <?php if ((int) $u['legacy'] === 0): ?>
                                        <form method="post" action="<?= e(url('/admin/users/' . (int) $u['user_id'] . '/signout')) ?>">
                                            <?= csrf_field() ?>
                                            <button type="submit" class="btn btn-secondary">Sign out everywhere</button>
                                        </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php if ($total > count($users) && $q === ''): ?>
                <p class="muted">Showing the newest <?= count($users) ?>. Search to find others.</p>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</section>
