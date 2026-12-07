<?php

declare(strict_types=1);

namespace Modules\Admin;

use Core\HttpException;
use Core\Response;

/** The signed-in admin's remembered devices, and forgetting them. */
final class DevicesController
{
    private Store $store;

    public function __construct()
    {
        $this->store = new Store();
    }

    public function index(): Response
    {
        $admin = Guard::require();

        return AuthController::page('devices', 'Remembered devices', [
            'devices' => $this->store->devicesFor((int) $admin['admin_id'], time()),
            'currentId' => Devices::currentId($this->store),
            'done' => is_string($_GET['done'] ?? null) ? $_GET['done'] : '',
        ]);
    }

    public function forget(array $params): Response
    {
        $admin = Guard::require();
        $adminId = (int) $admin['admin_id'];
        $deviceId = (int) ($params['id'] ?? 0);

        // Check before deleting: if it's this browser's device the cookie goes too.
        $isCurrent = Devices::currentId($this->store) === $deviceId;
        if (!$this->store->deleteDevice($adminId, $deviceId)) {
            throw new HttpException(404);
        }
        if ($isCurrent) {
            Devices::clearCookie();
        }

        Audit::record('device.forgotten', $adminId, (string) $admin['username'], "device $deviceId");

        return Response::redirect('/admin/devices?done=forgot');
    }

    public function forgetAll(): Response
    {
        $admin = Guard::require();
        $adminId = (int) $admin['admin_id'];

        $this->store->deleteDevices($adminId);
        Devices::clearCookie();
        Audit::record('device.forgotten', $adminId, (string) $admin['username'], 'all devices');

        return Response::redirect('/admin/devices?done=all');
    }
}
