<?php
declare(strict_types=1);
?>
<div class="field turnstile" data-turnstile data-sitekey="<?= e((string) getenv('TURNSTILE_SITE_KEY')) ?>"></div>
<p class="alert alert-error" data-turnstile-error role="alert" hidden></p>
