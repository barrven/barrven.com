<?php
declare(strict_types=1);

/**
 * @var string      $username
 * @var string      $email
 * @var string      $since
 * @var string|null $notice
 * @var string|null $error
 * @var string|null $pendingEmail  an address waiting for its confirmation code
 */
?>
<div class="account-settings">
    <p class="eyebrow">Your account</p>
    <h1 class="page-title">Settings</h1>

    <?php if ($notice): ?>
        <div class="alert alert-success" role="status"><?= e($notice) ?></div>
    <?php endif; ?>
    <?php if ($error): ?>
        <div class="alert alert-error" role="alert"><?= e($error) ?></div>
    <?php endif; ?>

    <section class="card settings-card">
        <h2>Details</h2>
        <dl class="settings-details">
            <dt>Username</dt>
            <dd><?= e($username) ?></dd>
            <?php if ($email !== ''): ?>
                <dt>Email</dt>
                <dd><?= e($email) ?></dd>
            <?php endif; ?>
            <?php if ($since !== ''): ?>
                <dt>Member since</dt>
                <dd><?= e($since) ?></dd>
            <?php endif; ?>
        </dl>
    </section>

    <section class="card settings-card">
        <h2>Change email</h2>
        <?php if ($pendingEmail !== null): ?>
            <p class="muted">
                A code was sent to <strong><?= e($pendingEmail) ?></strong>.
                <a href="<?= e(url('/account/settings/email')) ?>">Enter it to finish the change</a>.
            </p>
        <?php endif; ?>
        <p class="muted">We email a code to the new address, and your email only changes once you enter it.</p>
        <form method="post" action="<?= e(url('/account/settings/email')) ?>">
            <?= csrf_field() ?>
            <div class="field">
                <label for="newEmail">New email address</label>
                <input class="input" type="email" id="newEmail" name="email" maxlength="200" autocomplete="email" required>
            </div>
            <div class="field">
                <label for="emailPassword">Current password</label>
                <input class="input" type="password" id="emailPassword" name="current"
                       maxlength="72" autocomplete="current-password" required>
            </div>
            <button type="submit" class="btn">Send code</button>
        </form>
    </section>

    <section class="card settings-card">
        <h2>Change password</h2>
        <form method="post" action="<?= e(url('/account/settings/password')) ?>">
            <?= csrf_field() ?>
            <div class="field">
                <label for="current">Current password</label>
                <input class="input" type="password" id="current" name="current"
                       maxlength="72" autocomplete="current-password" required>
            </div>
            <div class="field">
                <label for="password">New password (8 or more characters)</label>
                <input class="input" type="password" id="password" name="password"
                       minlength="8" maxlength="72" autocomplete="new-password" required>
            </div>
            <div class="field">
                <label for="password2">Confirm new password</label>
                <input class="input" type="password" id="password2" name="password2"
                       minlength="8" maxlength="72" autocomplete="new-password" required>
            </div>
            <button type="submit" class="btn">Change password</button>
        </form>
    </section>

    <section class="card settings-card">
        <h2>Sign out everywhere</h2>
        <p class="muted">Ends your session in every browser and device, including this one.</p>
        <form method="post" action="<?= e(url('/account/settings/sign-out-everywhere')) ?>">
            <?= csrf_field() ?>
            <button type="submit" class="btn btn-secondary">Sign out everywhere</button>
        </form>
    </section>

    <section class="card settings-card settings-danger">
        <h2>Delete account</h2>
        <p class="muted">
            This permanently deletes your account and everything in it: your tier lists and their uploads,
            your quiz courses and your saved settings. It cannot be undone. Donations are kept, as payment records.
        </p>
        <form method="post" action="<?= e(url('/account/settings/delete')) ?>">
            <?= csrf_field() ?>
            <div class="field">
                <label for="deletePassword">Current password</label>
                <input class="input" type="password" id="deletePassword" name="current"
                       maxlength="72" autocomplete="current-password" required>
            </div>
            <div class="field">
                <label for="deleteConfirm">Type your username (<strong><?= e($username) ?></strong>) to confirm</label>
                <input class="input" type="text" id="deleteConfirm" name="confirm"
                       maxlength="50" autocomplete="off" autocapitalize="off" spellcheck="false" required>
            </div>
            <button type="submit" class="btn btn-danger">Delete my account</button>
        </form>
    </section>
</div>
