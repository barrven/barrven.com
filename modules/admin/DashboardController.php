<?php

declare(strict_types=1);

namespace Modules\Admin;

use Core\Log;
use Core\Response;
use Modules\Analytics\Report;

final class DashboardController
{
    public function index(): Response
    {
        $admin = Guard::require();

        $range = is_string($_GET['range'] ?? null) ? $_GET['range'] : Report::DEFAULT_RANGE;
        try {
            $stats = Report::forRange($range, time())->dashboard(time());
        } catch (\Throwable $e) {
            // A stats problem must never lock the owner out of the rest of the dashboard.
            Log::error('Visitor stats unavailable: ' . $e->getMessage(), 'admin');
            $stats = null;
        }

        return AuthController::page('dashboard', 'Admin', [
            'admin' => $admin,
            'stats' => $stats,
            'activity' => (new Store())->recentAudit(10),
        ], ['admin/admin.js']);
    }
}
