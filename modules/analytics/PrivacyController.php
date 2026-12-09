<?php

declare(strict_types=1);

namespace Modules\Analytics;

use Core\Response;
use Core\View;

/** GET /privacy: the privacy policy the cookie banner links to. */
final class PrivacyController
{
    public function show(): Response
    {
        return View::page('analytics', 'privacy', [], ['title' => 'Privacy policy', 'description' => 'What barrven.com stores about visitors and account holders: visitor stats, cookies, accounts, the contact form and the quiz generator.', 'styles' => ['analytics/privacy.css']]);
    }
}
