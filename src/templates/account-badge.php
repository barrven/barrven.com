<?php
declare(strict_types=1);

/**
 * The header's account badge, required from layout.php. Shows for any signed-in
 * visitor, and looks different for an admin (accent-filled, "Admin" label, link
 * to the portal) than for a site account (neutral). Anonymous visitors get nothing.
 * An admin who is also signed in to a site account is shown as the admin.
 * A failure here must never break the page, so any error just hides the badge.
 */
$badge = null;
try {
    $admin = Modules\Admin\Guard::current();
    if ($admin !== null) {
        $badge = ['kind' => 'admin', 'name' => (string) $admin['username'], 'action' => '/admin/logout'];
    } elseif (($account = Modules\Account\Auth::user()) !== null) {
        $badge = ['kind' => 'user', 'name' => $account['username'], 'action' => '/account/logout'];
    }
} catch (\Throwable $error) {
    Core\Log::error('Account badge unavailable: ' . $error->getMessage());
}

if ($badge === null) {
    return;
}
$isAdmin = $badge['kind'] === 'admin';
$initial = mb_strtoupper(mb_substr($badge['name'], 0, 1));
?>
            <details class="account-badge account-badge--<?= e($badge['kind']) ?>">
                <summary class="account-toggle" aria-label="<?= $isAdmin ? 'Admin account' : 'Account' ?>: <?= e($badge['name']) ?>" title="<?= e($badge['name']) ?>">
                    <span class="account-avatar" aria-hidden="true"><?= e($initial) ?></span>
<?php if ($isAdmin): ?>
                    <span class="account-tag">Admin</span>
<?php endif; ?>
                </summary>
                <div class="account-menu">
                    <p class="account-name"><?= e($badge['name']) ?></p>
                    <p class="account-role"><?= $isAdmin ? 'Administrator' : 'Site account' ?></p>
<?php if ($isAdmin): ?>
                    <a class="account-link" href="<?= e(url('/admin')) ?>">Admin portal</a>
<?php endif; ?>
                    <form method="post" action="<?= e(url($badge['action'])) ?>">
                        <?= csrf_field() ?>
                        <button type="submit" class="account-link">Sign out</button>
                    </form>
                </div>
            </details>
