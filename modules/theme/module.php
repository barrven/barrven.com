<?php

declare(strict_types=1);

use Modules\Theme\ThemeController;

// The header's theme picker posts here. Themes themselves live in
// public/assets/core/themes/*.css and are read by Core\Theme.
return [
    'title' => 'Theme',
    'nav' => null,
    'project' => false,
    'order' => 960,
    'routes' => [
        ['POST', '/theme', [ThemeController::class, 'save']],
    ],
];
