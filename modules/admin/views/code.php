<?php
declare(strict_types=1);

/** @var string|null $error */
?>
<section class="admin-card card">
    <p class="eyebrow">Admin</p>
    <h1 class="page-title">Enter your code</h1>
    <p class="muted">Open your authenticator app and type the 6-digit code for this site.</p>

    <?php if ($error): ?>
        <div class="alert alert-error" role="alert"><?= e($error) ?></div>
    <?php endif; ?>

    <form method="post" action="<?= e(url('/admin/2fa')) ?>">
        <?= csrf_field() ?>
        <div class="field">
            <label for="code">6-digit code</label>
            <input class="input admin-code" type="text" id="code" name="code" inputmode="numeric"
                   pattern="[0-9 ]*" maxlength="7" autocomplete="one-time-code" required autofocus>
        </div>
        <button type="submit" class="btn btn-block">Sign in</button>
    </form>

    <p class="muted admin-links"><a href="<?= e(url('/admin/login')) ?>">Start over</a></p>
</section>
