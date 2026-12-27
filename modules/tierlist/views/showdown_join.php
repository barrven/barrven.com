<?php
declare(strict_types=1);

/**
 * @var string|null $error
 * @var string      $code
 * @var string      $name
 */
?>
<section class="tierlist-login card">
    <p class="eyebrow">Tier List Maker</p>
    <h1 class="page-title">Join a room</h1>
    <p class="muted">Enter the room code you were given and the name to show to the group. You don't need an account.</p>

    <?php if ($error): ?>
        <div class="alert alert-error" role="alert"><?= e($error) ?></div>
    <?php endif; ?>

    <form method="post" action="<?= e(url('/tierlist/join')) ?>">
        <?= csrf_field() ?>
        <div class="field">
            <label for="code">Room code</label>
            <input class="input showdown-code-input" type="text" id="code" name="code" value="<?= e($code) ?>"
                   minlength="6" maxlength="6" pattern="[A-Za-z0-9]{6}" autocomplete="off" autocapitalize="characters"
                   required <?= $code === '' ? 'autofocus' : '' ?>>
        </div>
        <div class="field">
            <label for="name">Your name</label>
            <input class="input" type="text" id="name" name="name" value="<?= e($name) ?>"
                   maxlength="30" autocomplete="nickname" required <?= $code !== '' ? 'autofocus' : '' ?>>
        </div>
        <button type="submit" class="btn btn-block">Join</button>
    </form>
</section>
