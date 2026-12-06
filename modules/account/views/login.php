<?php
declare(strict_types=1);

use Modules\Account\Auth;

/**
 * @var string|null $error
 * @var string|null $notice
 * @var string      $username
 * @var string      $next
 */
?>
<section class="account-form card">
    <p class="eyebrow">Your account</p>
    <h1 class="page-title">Log in</h1>
    <p class="muted">One account works for the Tier List Maker and Infini Quiz.</p>

    <?php if ($notice): ?>
        <div class="alert alert-success" role="status"><?= e($notice) ?></div>
    <?php endif; ?>
    <?php if ($error): ?>
        <div class="alert alert-error" role="alert"><?= e($error) ?></div>
    <?php endif; ?>

    <form method="post" action="<?= e(url('/account/login')) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="next" value="<?= e($next) ?>">
        <div class="field">
            <label for="username">Username</label>
            <input class="input" type="text" id="username" name="username" value="<?= e($username) ?>"
                   maxlength="50" autocomplete="username" required autofocus>
        </div>
        <div class="field">
            <label for="password">Password</label>
            <input class="input" type="password" id="password" name="password"
                   maxlength="72" autocomplete="current-password" required>
        </div>
        <?php require __DIR__ . '/_turnstile.php'; ?>
        <button type="submit" class="btn btn-block">Log in</button>
    </form>

    <p class="muted account-links">
        <a href="<?= e(url('/account/forgot')) ?>">Forgot your password?</a><br>
        New here? <a href="<?= e(url(Auth::registerUrl($next))) ?>">Create an account</a>
    </p>
</section>
