<?php

declare(strict_types=1);

use Modules\Account\AuthController;

// Site accounts, shared by the tier list and the quiz. Not in the nav or on /projects.
return [
    'title' => 'Account',
    'nav' => null,
    'url' => '/account/login',
    'project' => false,
    'order' => 90,
    'routes' => [
        ['GET', '/account/login', [AuthController::class, 'loginForm']],
        ['POST', '/account/login', [AuthController::class, 'login']],
        ['POST', '/account/logout', [AuthController::class, 'logout']],
        ['GET', '/account/register', [AuthController::class, 'registerForm']],
        ['POST', '/account/register', [AuthController::class, 'register']],
        ['GET', '/account/verify', [AuthController::class, 'verifyForm']],
        ['POST', '/account/verify', [AuthController::class, 'verify']],
        ['POST', '/account/verify/resend', [AuthController::class, 'resendCode']],
        ['GET', '/account/forgot', [AuthController::class, 'forgotForm']],
        ['POST', '/account/forgot', [AuthController::class, 'forgot']],
        ['GET', '/account/reset', [AuthController::class, 'resetForm']],
        ['POST', '/account/reset', [AuthController::class, 'reset']],
    ],
];
