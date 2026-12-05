<?php

declare(strict_types=1);

use Modules\Admin\AuthController;
use Modules\Admin\DashboardController;

return [
    'title' => 'Admin',
    'description' => 'Site administration.',
    'nav' => null,       // never linked from the public nav
    'url' => '/admin',
    'project' => false,  // never listed on /projects
    'order' => 900,
    'routes' => [
        ['GET', '/admin', [DashboardController::class, 'index']],
        ['GET', '/admin/login', [AuthController::class, 'loginForm']],
        ['POST', '/admin/login', [AuthController::class, 'login']],
        ['GET', '/admin/2fa', [AuthController::class, 'codeForm']],
        ['POST', '/admin/2fa', [AuthController::class, 'code']],
        ['POST', '/admin/logout', [AuthController::class, 'logout']],
    ],
];
