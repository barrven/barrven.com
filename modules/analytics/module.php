<?php

declare(strict_types=1);

use Modules\Analytics\Collector;
use Modules\Analytics\ConsentController;
use Modules\Analytics\PrivacyController;

// Visitor stats, the cookie banner's endpoint and the privacy policy.
// public/assets/core/visit.js (on every page via the layout) posts to /visit;
// the banner (src/templates/consent-banner.php + core/consent.js) posts to
// /consent; the numbers are shown on /admin.
return [
    'title' => 'Visitor stats',
    'nav' => null,
    'project' => false,
    'order' => 950,
    'sitemap' => static fn (): array => [['loc' => '/privacy']],
    'routes' => [
        ['POST', '/visit', [Collector::class, 'collect']],
        ['POST', '/consent', [ConsentController::class, 'save']],
        ['GET', '/privacy', [PrivacyController::class, 'show']],
    ],
];
