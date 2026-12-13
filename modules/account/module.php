<?php

declare(strict_types=1);

use Modules\Account\AuthController;
use Modules\Account\SettingsController;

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
        ['GET', '/account/settings', [SettingsController::class, 'show']],
        ['POST', '/account/settings/password', [SettingsController::class, 'changePassword']],
        ['POST', '/account/settings/sign-out-everywhere', [SettingsController::class, 'signOutEverywhere']],
        ['POST', '/account/settings/email', [SettingsController::class, 'changeEmail']],
        ['GET', '/account/settings/email', [SettingsController::class, 'emailForm']],
        ['POST', '/account/settings/email/confirm', [SettingsController::class, 'confirmEmail']],
        ['POST', '/account/settings/email/cancel', [SettingsController::class, 'cancelEmail']],
        ['POST', '/account/settings/delete', [SettingsController::class, 'deleteAccount']],
    ],
];
