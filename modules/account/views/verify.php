<?php
declare(strict_types=1);

use Modules\Account\Auth;
use Modules\Account\AuthController;
use Modules\Account\SignupCode;

/**
 * @var string|null $error
 * @var string|null $notice
 * @var string      $email
 * @var bool        $canResend
 * @var string      $next       where the finished sign-up goes
 */
?>
<section class="account-form card">
    <p class="eyebrow">Your account</p>
    <h1 class="page-title">Check your email</h1>
    <p class="muted">
        A <?= SignupCode::LENGTH ?>-digit code was sent to <strong><?= e($email) ?></strong>.
        Copy it into the box below to finish creating your account. It expires in <?= intdiv(AuthController::CODE_TTL, 60) ?> minutes.
    </p>

    <?php if ($notice): ?>
        <div class="alert alert-success" role="status"><?= e($notice) ?></div>
    <?php endif; ?>
    <?php if ($error): ?>
        <div class="alert alert-error" role="alert"><?= e($error) ?></div>
    <?php endif; ?>

    <form method="post" action="<?= e(url('/account/verify')) ?>">
        <?= csrf_field() ?>
        <div class="field">
            <label for="code">Code</label>
            <input class="input account-code" type="text" id="code" name="code"
                   inputmode="numeric" autocomplete="one-time-code" maxlength="20" required autofocus>
        </div>
        <button type="submit" class="btn btn-block">Create account</button>
    </form>

    <div class="account-links">
        <?php if ($canResend): ?>
            <form method="post" action="<?= e(url('/account/verify/resend')) ?>">
                <?= csrf_field() ?>
                <span class="muted">No email? Check your spam folder, or</span>
                <button type="submit" class="account-link-button">send a new code</button>
            </form>
        <?php endif; ?>
        <p class="muted">Wrong address? <a href="<?= e(url(Auth::registerUrl($next))) ?>">Start again</a></p>
    </div>
</section>
