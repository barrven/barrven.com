<?php
declare(strict_types=1);

/** @var int|float $min dollars */
/** @var int|float $max dollars */
/** @var bool $available */
$presets = [5, 10, 25, 50];
?>
<section class="donate">
    <p class="eyebrow">Support</p>
    <h1>Support this site</h1>
    <p class="lede">Everything here is free. If it helped you practice, study or just made you smile, you can chip in toward the hosting and my time.</p>

<?php if (!$available): ?>
    <p class="alert alert-error" role="alert">Donations aren't available right now. Please check back later.</p>
<?php else: ?>
    <form class="donate-form" method="post" action="<?= e(url('/donate/checkout')) ?>" data-donate-form
          data-min="<?= e((string) $min) ?>" data-max="<?= e((string) $max) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="request_id" value="" data-request-id>

        <fieldset class="field donate-frequency">
            <legend>How often</legend>
            <label><input type="radio" name="frequency" value="once" checked> One time</label>
            <label><input type="radio" name="frequency" value="month"> Monthly</label>
        </fieldset>

        <fieldset class="field">
            <legend>Amount (CAD)</legend>
            <div class="donate-presets">
<?php foreach ($presets as $preset): ?>
                <button type="button" class="btn btn-secondary" data-preset="<?= e((string) $preset) ?>">$<?= e((string) $preset) ?></button>
<?php endforeach; ?>
            </div>
            <label for="donate-amount" class="hint">Or enter your own, from $<?= e((string) $min) ?> to $<?= e(number_format((float) $max)) ?> CAD</label>
            <input class="input" type="text" id="donate-amount" name="amount" inputmode="decimal"
                   autocomplete="off" maxlength="8" placeholder="10" value="10" required>
        </fieldset>

        <p class="alert alert-error" data-donate-error role="alert" hidden></p>
        <button type="submit" class="btn btn-block" data-donate-submit>Donate with Stripe</button>
        <p class="muted donate-note">You'll finish on Stripe's secure page. Card details never touch this site. A monthly gift can be cancelled any time from the link in your Stripe receipt email.</p>
    </form>
<?php endif; ?>
</section>
