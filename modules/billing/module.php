<?php

declare(strict_types=1);

use Modules\Billing\BillingController;

// Subscriptions, groundwork only: no pages yet. See docs/setup.md.
// POST /billing/webhook is exempt from the CSRF check: see Core\Security::CSRF_EXEMPT.
return [
    'title' => 'Billing',
    'nav' => null,
    'project' => false,
    'order' => 975,
    'routes' => [
        ['POST', '/billing/webhook', [BillingController::class, 'webhook']],
    ],
];
