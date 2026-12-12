<?php
declare(strict_types=1);

/**
 * @var array<string, mixed>|null $donation the row for the ?t= token, or null
 * @var string $returnTo site-relative path of the page the donor came from
 */

$status = is_array($donation) ? (string) $donation['status'] : '';
$monthly = is_array($donation) && $donation['mode'] === 'subscription';
?>
<section class="donate">
<?php if ($status === 'completed'): ?>
    <p class="eyebrow">Confirmation</p>
    <h1>Thank you!</h1>
    <p class="lede">Your <?= $monthly ? 'monthly ' : '' ?>donation of $<?= e(number_format((int) $donation['amount'] / 100, 2)) ?> <?= e(strtoupper((string) $donation['currency'])) ?> went through. <?= str_starts_with((string) getenv('STRIPE_SECRET_KEY'), 'sk_test_') ? '(Test mode: Stripe does not email receipts.)' : 'Stripe is emailing you a receipt.' ?></p>
    <p><a class="btn" href="<?= e(url($returnTo)) ?>">OK</a></p>
<?php elseif ($status === 'pending'): ?>
    <h1>Almost there</h1>
    <p class="lede">Stripe hasn't confirmed your payment yet. This can take a moment, or longer for bank payments. Reload this page in a minute.</p>
<?php elseif ($status === 'failed'): ?>
    <h1>Payment didn't go through</h1>
    <p class="alert alert-error" role="alert">Stripe reported that the payment failed, so you weren't charged.</p>
    <p><a class="btn" href="<?= e(url('/donate')) ?>">Try again</a></p>
<?php elseif ($status === 'expired'): ?>
    <h1>Checkout expired</h1>
    <p class="lede">That checkout timed out and nothing was charged.</p>
    <p><a class="btn" href="<?= e(url('/donate')) ?>">Start again</a></p>
<?php else: ?>
    <h1>Donation not found</h1>
    <p class="lede">This link doesn't match a donation.</p>
    <p><a class="btn btn-secondary" href="<?= e(url('/donate')) ?>">Back to the donate page</a></p>
<?php endif; ?>
</section>
