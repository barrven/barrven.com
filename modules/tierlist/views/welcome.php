<?php
declare(strict_types=1);

use Modules\Account\Auth;

/** /tierlist for someone who isn't signed in: join a room with a code, or sign in to make lists. */
?>
<p class="eyebrow">Tier List Maker</p>
<h1 class="page-title">Rank things together</h1>

<div class="tierlist-welcome">
    <section class="card">
        <h2 class="showdown-heading">Join a room</h2>
        <p>Got a room code? Enter it to vote with the group. You don't need an account.</p>
        <form method="get" action="<?= e(url('/tierlist/join')) ?>">
            <div class="field">
                <label for="code">Room code</label>
                <input class="input showdown-code-input" type="text" id="code" name="code" inputmode="numeric" minlength="4" maxlength="4"
                       pattern="[0-9]{4}" autocomplete="off" required>
            </div>
            <button type="submit" class="btn btn-block">Join</button>
        </form>
    </section>
    <section class="card">
        <h2 class="showdown-heading">Make your own list</h2>
        <p>Upload memes, cars or anything else, sort them into tiers yourself, or open a room and let your friends vote.</p>
        <div class="btn-row">
            <a class="btn" href="<?= e(url(Auth::loginUrl('/tierlist'))) ?>">Log in</a>
            <a class="btn btn-secondary" href="<?= e(url(Auth::registerUrl('/tierlist'))) ?>">Create an account</a>
        </div>
    </section>
</div>
