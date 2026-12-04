<?php
declare(strict_types=1);

/** The "Contact me" dialog, included once by layout.php so every page can open it. */
?>
<div class="dialog-overlay" id="contactDialog" hidden>
    <div class="dialog" role="dialog" aria-modal="true" aria-labelledby="contactTitle">
        <div class="dialog-header">
            <h2 id="contactTitle">Contact me</h2>
            <button type="button" class="dialog-close" data-close-dialog aria-label="Close">&times;</button>
        </div>
        <form id="contactForm" data-url="<?= e(url('/contact')) ?>">
            <div class="field">
                <label for="contactName">Name</label>
                <input class="input" type="text" id="contactName" name="name" maxlength="100" required autocomplete="name">
            </div>
            <div class="field">
                <label for="contactEmail">Email</label>
                <input class="input" type="email" id="contactEmail" name="email" maxlength="200" required autocomplete="email">
            </div>
            <div class="field">
                <label for="contactPhone">Phone (optional)</label>
                <input class="input" type="tel" id="contactPhone" name="phone" maxlength="50" autocomplete="tel">
            </div>
            <div class="field">
                <label for="contactMessage">Message</label>
                <textarea class="input" id="contactMessage" name="message" rows="5" maxlength="5000" required></textarea>
            </div>
            <div class="field" id="contactCaptcha" data-sitekey="<?= e((string) getenv('TURNSTILE_SITE_KEY')) ?>"></div>
            <div class="contact-hp" aria-hidden="true">
                <label>Leave this empty <input type="text" name="website" tabindex="-1" autocomplete="off"></label>
            </div>
            <p class="alert alert-error" data-form-error hidden></p>
            <p class="alert alert-success" data-form-success hidden>Thanks! Your message has been sent.</p>
            <button type="submit" class="btn btn-block">Send message</button>
        </form>
    </div>
</div>
