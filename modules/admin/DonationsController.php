<?php

declare(strict_types=1);

namespace Modules\Admin;

use Core\Response;
use Modules\Donate\Store as DonateStore;

/**
 * Donations taken through /donate. Owner only: it is financial data. Read-only:
 * Stripe is the record of truth, so there is nothing here to change or delete.
 */
final class DonationsController
{
    public function index(): Response
    {
        Guard::require('owner');

        $status = $this->param('status');
        $mode = $this->param('mode');
        $store = new DonateStore();

        return AuthController::page('donations', 'Donations', [
            'items' => $store->list($status, $mode, 200),
            'matches' => $store->count($status, $mode),
            'summary' => $store->summary(),
            'status' => $status,
            'mode' => $mode,
        ]);
    }

    private function param(string $key): string
    {
        return is_string($_GET[$key] ?? null) ? mb_substr(trim($_GET[$key]), 0, 20) : '';
    }
}
