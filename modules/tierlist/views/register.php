<?php
declare(strict_types=1);

/**
 * @var string|null $error
 * @var string      $username
 * @var string      $email
 */
?>
<section class="tierlist-login card">
    <p class="eyebrow">Tier List Maker</p>
    <h1 class="page-title">Create an account</h1>
    <p class="muted">
        Username: letters, numbers, underscores and hyphens. Your email is only used to reset your password.
        If you used Tier List Maker before passwords existed, enter your old username to claim it.
    </p>

    <?php if ($error): ?>
        <div class="alert alert-error" role="alert"><?= e($error) ?></div>
    <?php endif; ?>

    <form method="post" action="<?= e(url('/tierlist/register')) ?>">
        <?= csrf_field() ?>
        <div class="field">
            <label for="username">Username</label>
            <input class="input" type="text" id="username" name="username" value="<?= e($username) ?>"
                   minlength="3" maxlength="30" pattern="[a-zA-Z0-9][a-zA-Z0-9_\-]*"
                   autocomplete="username" required autofocus>
        </div>
        <div class="field">
            <label for="email">Email</label>
            <input class="input" type="email" id="email" name="email" value="<?= e($email) ?>"
                   maxlength="200" autocomplete="email" required>
        </div>
        <div class="field">
            <label for="password">Password (8 or more characters)</label>
            <input class="input" type="password" id="password" name="password"
                   minlength="8" maxlength="72" autocomplete="new-password" required>
        </div>
        <div class="field">
            <label for="password2">Confirm password</label>
            <input class="input" type="password" id="password2" name="password2"
                   minlength="8" maxlength="72" autocomplete="new-password" required>
        </div>
        <?php require __DIR__ . '/_turnstile.php'; ?>
        <button type="submit" class="btn btn-block">Create account</button>
    </form>

    <p class="muted auth-links">Already have an account? <a href="<?= e(url('/tierlist/login')) ?>">Log in</a></p>
</section>
