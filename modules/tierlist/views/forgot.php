<?php
declare(strict_types=1);

/**
 * @var string|null $error
 * @var string      $email
 * @var bool        $sent
 */
?>
<section class="tierlist-login card">
    <p class="eyebrow">Tier List Maker</p>
    <h1 class="page-title">Reset your password</h1>

    <?php if ($sent): ?>
        <div class="alert alert-success" role="status">
            If an account uses that email, a reset link is on its way. It expires in an hour.
        </div>
    <?php else: ?>
        <p class="muted">Enter the email on your account and we'll send you a link to choose a new password.</p>

        <?php if ($error): ?>
            <div class="alert alert-error" role="alert"><?= e($error) ?></div>
        <?php endif; ?>

        <form method="post" action="<?= e(url('/tierlist/forgot')) ?>">
            <?= csrf_field() ?>
            <div class="field">
                <label for="email">Email</label>
                <input class="input" type="email" id="email" name="email" value="<?= e($email) ?>"
                       maxlength="200" autocomplete="email" required autofocus>
            </div>
            <?php require __DIR__ . '/_turnstile.php'; ?>
            <button type="submit" class="btn btn-block">Send reset link</button>
        </form>
    <?php endif; ?>

    <p class="muted auth-links"><a href="<?= e(url('/tierlist/login')) ?>">Back to log in</a></p>
</section>
