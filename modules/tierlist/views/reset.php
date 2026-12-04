<?php
declare(strict_types=1);

/**
 * @var string|null $error
 * @var string      $token
 */
?>
<section class="tierlist-login card">
    <p class="eyebrow">Tier List Maker</p>
    <h1 class="page-title">Choose a new password</h1>

    <?php if ($error): ?>
        <div class="alert alert-error" role="alert"><?= e($error) ?></div>
    <?php endif; ?>

    <form method="post" action="<?= e(url('/tierlist/reset')) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="token" value="<?= e($token) ?>">
        <div class="field">
            <label for="password">New password (8 or more characters)</label>
            <input class="input" type="password" id="password" name="password"
                   minlength="8" maxlength="72" autocomplete="new-password" required autofocus>
        </div>
        <div class="field">
            <label for="password2">Confirm new password</label>
            <input class="input" type="password" id="password2" name="password2"
                   minlength="8" maxlength="72" autocomplete="new-password" required>
        </div>
        <button type="submit" class="btn btn-block">Change password</button>
    </form>
</section>
