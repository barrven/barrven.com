<?php

declare(strict_types=1);

use Modules\Donate\DonateController;

// Donations through Stripe-hosted Checkout. Setup, env vars and webhook: docs/setup.md.
// POST /donate/webhook is exempt from the CSRF check: see Core\Security::CSRF_EXEMPT.
return [
    'title' => 'Donate',
    'description' => 'Support the site with a one-time or monthly donation.',
    'nav' => null,
    'project' => false,
    'order' => 970,
    'sitemap' => static fn (): array => [['loc' => '/donate']],
    'routes' => [
        ['GET', '/donate', [DonateController::class, 'index']],
        ['POST', '/donate/checkout', [DonateController::class, 'checkout']],
        ['GET', '/donate/thanks', [DonateController::class, 'thanks']],
        ['POST', '/donate/webhook', [DonateController::class, 'webhook']],
    ],
];
