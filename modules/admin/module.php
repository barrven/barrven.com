<?php

declare(strict_types=1);

use Modules\Admin\AuthController;
use Modules\Admin\DashboardController;
use Modules\Admin\DevicesController;
use Modules\Admin\DonationsController;
use Modules\Admin\FeedbackController;
use Modules\Admin\IpLabelsController;
use Modules\Admin\QuestionsController;
use Modules\Admin\UsersController;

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
        ['GET', '/admin/devices', [DevicesController::class, 'index']],
        ['POST', '/admin/devices/forget-all', [DevicesController::class, 'forgetAll']],
        ['POST', '/admin/devices/{id:\d+}/forget', [DevicesController::class, 'forget']],
        ['GET', '/admin/users', [UsersController::class, 'index']],
        ['POST', '/admin/users/{id:\d+}/unlock', [UsersController::class, 'unlock']],
        ['POST', '/admin/users/{id:\d+}/signout', [UsersController::class, 'signOut']],
        ['GET', '/admin/ips', [IpLabelsController::class, 'index']],
        ['POST', '/admin/ips', [IpLabelsController::class, 'save']],
        ['POST', '/admin/ips/delete', [IpLabelsController::class, 'delete']],
        ['GET', '/admin/questions', [QuestionsController::class, 'index']],
        ['GET', '/admin/questions/{id:\d+}', [QuestionsController::class, 'show']],
        ['POST', '/admin/questions/{id:\d+}/comments/{comment:\d+}/delete', [QuestionsController::class, 'deleteComment']],
        ['GET', '/admin/donations', [DonationsController::class, 'index']],
        ['GET', '/admin/feedback', [FeedbackController::class, 'index']],
        ['POST', '/admin/feedback/mark-all-read', [FeedbackController::class, 'markAllRead']],
        ['GET', '/admin/feedback/keys', [FeedbackController::class, 'keys']],
        ['POST', '/admin/feedback/keys', [FeedbackController::class, 'createKey']],
        ['POST', '/admin/feedback/keys/{id:\d+}/revoke', [FeedbackController::class, 'revokeKey']],
        ['GET', '/admin/feedback/attachment/{id:\d+}', [FeedbackController::class, 'attachment']],
        ['GET', '/admin/feedback/{id:\d+}', [FeedbackController::class, 'show']],
        ['POST', '/admin/feedback/{id:\d+}', [FeedbackController::class, 'update']],
        ['POST', '/admin/feedback/{id:\d+}/unread', [FeedbackController::class, 'unread']],
        ['POST', '/admin/feedback/{id:\d+}/delete', [FeedbackController::class, 'delete']],
    ],
];
