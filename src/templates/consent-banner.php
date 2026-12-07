<?php
declare(strict_types=1);

/**
 * Cookie banner, on every page (required from layout.php). Hidden once the
 * visitor has chosen; "Cookie settings" in the footer shows it again.
 * consent.js posts the choice with fetch; without JavaScript it is a normal
 * form that posts and comes back to this page. Accept and Reject are the same
 * size, side by side, so saying no is as easy as saying yes.
 *
 * @var string $currentPath
 */
?>
<section class="consent-banner" id="consentBanner" aria-label="Cookie consent" data-consent-banner<?= Core\Consent::choice() !== null ? ' hidden' : '' ?>>
    <form class="consent-inner" method="post" action="<?= e(url('/consent')) ?>" data-consent-form>
        <?= csrf_field() ?>
        <input type="hidden" name="return" value="<?= e($currentPath) ?>">
        <p class="consent-text">This site uses cookies and stores your IP address for visitor stats. <a href="<?= e(url('/privacy')) ?>">Privacy policy</a></p>
        <div class="consent-actions">
            <button type="submit" class="btn btn-secondary" name="choice" value="denied">Reject</button>
            <button type="submit" class="btn" name="choice" value="granted">Accept</button>
        </div>
    </form>
</section>
