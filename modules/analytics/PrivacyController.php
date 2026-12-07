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
        return View::page('analytics', 'privacy', [], ['title' => 'Privacy policy', 'styles' => ['analytics/privacy.css']]);
    }
}
