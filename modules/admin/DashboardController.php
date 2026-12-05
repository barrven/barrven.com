<?php

declare(strict_types=1);

namespace Modules\Admin;

use Core\Response;

final class DashboardController
{
    public function index(): Response
    {
        $admin = Guard::require();

        return AuthController::page('dashboard', 'Admin', [
            'admin' => $admin,
            'activity' => (new Store())->recentAudit(10),
        ]);
    }
}
