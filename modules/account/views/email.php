<?php
declare(strict_types=1);

use Modules\Account\SettingsController;
use Modules\Account\SignupCode;

/**
 * @var string      $email  the new address the code was sent to
 * @var string|null $error
 */
?>
<section class="account-form card">
    <p class="eyebrow">Your account</p>
    <h1 class="page-title">Check your email</h1>
    <p class="muted">
        A <?= SignupCode::LENGTH ?>-digit code was sent to <strong><?= e($email) ?></strong>.
        Enter it below to make that your account's email. It expires in <?= intdiv(SettingsController::CODE_TTL, 60) ?> minutes.
    </p>

    <?php if ($error): ?>
        <div class="alert alert-error" role="alert"><?= e($error) ?></div>
    <?php endif; ?>

    <form method="post" action="<?= e(url('/account/settings/email/confirm')) ?>">
        <?= csrf_field() ?>
        <div class="field">
            <label for="code">Code</label>
            <input class="input account-code" type="text" id="code" name="code"
                   inputmode="numeric" autocomplete="one-time-code" maxlength="20" required autofocus>
        </div>
        <button type="submit" class="btn btn-block">Change email</button>
    </form>

    <div class="account-links">
        <form method="post" action="<?= e(url('/account/settings/email/cancel')) ?>">
            <?= csrf_field() ?>
            <span class="muted">Wrong address or no email?</span>
            <button type="submit" class="account-link-button">Cancel and start again</button>
        </form>
    </div>
</section>
