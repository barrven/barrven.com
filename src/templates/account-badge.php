<?php
declare(strict_types=1);

/**
 * The header's account badge, required from layout.php. Shows for any signed-in
 * visitor, and looks different for an admin (accent-filled, "Admin" label, link
 * to the portal) than for a site account (neutral). Anonymous visitors get a "Sign in"
 * menu (sign in or create an account, coming back to this page), except on the admin
 * portal and the account pages themselves.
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
    $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
    $path = (string) parse_url($uri, PHP_URL_PATH);
    if ($path === '/admin' || str_starts_with($path, '/admin/') || str_starts_with($path, '/account/')) {
        return;
    }
    try {
        $loginUrl = Modules\Account\Auth::loginUrl($uri);
        $registerUrl = Modules\Account\Auth::registerUrl($uri);
    } catch (\Throwable $error) {
        return;
    }
?>
            <details class="account-badge account-badge--anon">
                <summary class="account-toggle" aria-label="Sign in or create an account" title="Sign in">
                    <span class="account-avatar" aria-hidden="true">
                        <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="8" r="4"/><path d="M4 21c0-4.4 3.6-7 8-7s8 2.6 8 7"/></svg>
                    </span>
                    <span class="account-signin">Sign in</span>
                </summary>
                <div class="account-menu">
                    <p class="account-role">Sign in to use your lists and quizzes anywhere.</p>
                    <a class="account-link" href="<?= e(url($loginUrl)) ?>">Sign in</a>
                    <a class="account-link" href="<?= e(url($registerUrl)) ?>">Create an account</a>
                </div>
            </details>
<?php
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
<?php if ($isAdmin): ?>
                    <p class="account-name"><?= e($badge['name']) ?></p>
                    <p class="account-role">Administrator</p>
<?php else: ?>
                    <a class="account-head" href="<?= e(url('/account/settings')) ?>" title="Account settings" aria-label="Account settings for <?= e($badge['name']) ?>">
                        <span class="account-head-text">
                            <span class="account-name"><?= e($badge['name']) ?></span>
                            <span class="account-role">Site account</span>
                        </span>
                        <svg class="account-gear" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 1 1-4 0v-.09a1.65 1.65 0 0 0-1-1.51 1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 1 1 0-4h.09a1.65 1.65 0 0 0 1.51-1 1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33h.01a1.65 1.65 0 0 0 1-1.51V3a2 2 0 1 1 4 0v.09a1.65 1.65 0 0 0 1 1.51h.01a1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82v.01a1.65 1.65 0 0 0 1.51 1H21a2 2 0 1 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1Z"/></svg>
                    </a>
<?php endif; ?>
<?php if ($isAdmin): ?>
                    <a class="account-link" href="<?= e(url('/admin')) ?>">Admin portal</a>
<?php endif; ?>
                    <form method="post" action="<?= e(url($badge['action'])) ?>">
                        <?= csrf_field() ?>
                        <button type="submit" class="account-link">Sign out</button>
                    </form>
                </div>
            </details>
