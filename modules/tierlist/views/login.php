<?php
declare(strict_types=1);

/**
 * @var string|null $error
 * @var string|null $notice
 * @var string      $username
 */
?>
<section class="tierlist-login card">
    <p class="eyebrow">Tier List Maker</p>
    <h1 class="page-title">Log in</h1>

    <?php if ($notice): ?>
        <div class="alert alert-success" role="status"><?= e($notice) ?></div>
    <?php endif; ?>
    <?php if ($error): ?>
        <div class="alert alert-error" role="alert"><?= e($error) ?></div>
    <?php endif; ?>

    <form method="post" action="<?= e(url('/tierlist/login')) ?>">
        <?= csrf_field() ?>
        <div class="field">
            <label for="username">Username</label>
            <input class="input" type="text" id="username" name="username" value="<?= e($username) ?>"
                   maxlength="30" autocomplete="username" required autofocus>
        </div>
        <div class="field">
            <label for="password">Password</label>
            <input class="input" type="password" id="password" name="password"
                   maxlength="72" autocomplete="current-password" required>
        </div>
        <?php require __DIR__ . '/_turnstile.php'; ?>
        <button type="submit" class="btn btn-block">Log in</button>
    </form>

    <p class="muted auth-links">
        <a href="<?= e(url('/tierlist/forgot')) ?>">Forgot your password?</a><br>
        New here? <a href="<?= e(url('/tierlist/register')) ?>">Create an account</a>
    </p>
</section>
