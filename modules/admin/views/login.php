<?php
declare(strict_types=1);

/**
 * @var string|null $error
 * @var string      $username
 */
?>
<section class="admin-card card">
    <p class="eyebrow">Admin</p>
    <h1 class="page-title">Sign in</h1>

    <?php if ($error): ?>
        <div class="alert alert-error" role="alert"><?= e($error) ?></div>
    <?php endif; ?>

    <form method="post" action="<?= e(url('/admin/login')) ?>">
        <?= csrf_field() ?>
        <div class="field">
            <label for="username">Username</label>
            <input class="input" type="text" id="username" name="username" value="<?= e($username) ?>"
                   maxlength="60" autocomplete="username" required autofocus>
        </div>
        <div class="field">
            <label for="password">Password</label>
            <input class="input" type="password" id="password" name="password"
                   maxlength="200" autocomplete="current-password" required>
        </div>
        <div class="field admin-remember">
            <label>
                <input type="checkbox" name="remember" value="1">
                Remember this device for <?= (int) Modules\Admin\Devices::DAYS ?> days
            </label>
            <p class="muted">Only on a device you own. You can forget it later under Devices.</p>
        </div>
        <button type="submit" class="btn btn-block">Continue</button>
    </form>
</section>
