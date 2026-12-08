<?php

declare(strict_types=1);

use Modules\Feedback\ApiController;

// Feedback from other software (native and web). Reviewed in /admin/feedback.
// POST /api/feedback is exempt from the CSRF check: see Core\Security::CSRF_EXEMPT.
return [
    'title' => 'Feedback API',
    'nav' => null,
    'project' => false,
    'order' => 960,
    'routes' => [
        ['POST', '/api/feedback', [ApiController::class, 'submit']],
        ['OPTIONS', '/api/feedback', [ApiController::class, 'preflight']],
        ['GET', '/api/feedback/schema', [ApiController::class, 'schema']],
    ],
];
