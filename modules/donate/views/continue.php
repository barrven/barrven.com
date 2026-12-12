<?php
declare(strict_types=1);

/** @var string|null $url Stripe Checkout URL, or null when the donation could not start */
/** @var string $error shown when $url is null */
?>
<section class="donate">
<?php if (is_string($url) && $url !== ''): ?>
    <h1>Continue to Stripe</h1>
    <p class="lede">Your donation is ready. Stripe takes the payment on its own secure page.</p>
    <p><a class="btn" href="<?= e($url) ?>" rel="noopener">Continue to Stripe</a></p>
<?php else: ?>
    <h1>Donation not started</h1>
    <p class="alert alert-error" role="alert"><?= e($error ?? 'Something went wrong.') ?></p>
    <p><a class="btn btn-secondary" href="<?= e(url('/donate')) ?>">Back</a></p>
<?php endif; ?>
</section>
