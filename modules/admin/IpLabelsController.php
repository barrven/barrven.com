<?php

declare(strict_types=1);

namespace Modules\Admin;

use Core\ClientIp;
use Core\HttpException;
use Core\Request;
use Core\Response;
use Modules\Analytics\IpLabels;

/**
 * Labels for visitor IP addresses, and leaving them out of the stats
 * (Modules\Analytics\IpLabels). Owner only: IP addresses are personal data.
 */
final class IpLabelsController
{
    public function index(): Response
    {
        Guard::require('owner');

        $labels = new IpLabels();
        $ip = IpLabels::normalize(Request::query('ip')) ?? '';
        $current = $ip === '' ? null : $labels->find($ip);

        return AuthController::page('ips', 'Visitor IPs', [
            'entries' => $labels->all(),
            'form' => ['ip' => $ip, 'label' => $current['label'] ?? '', 'excluded' => $current['excluded'] ?? false, 'exists' => $current !== null],
            'yourIp' => IpLabels::normalize(ClientIp::resolve($_SERVER)),
            'done' => Request::query('done'),
        ]);
    }

    public function save(): Response
    {
        $admin = Guard::require('owner');

        $ip = IpLabels::normalize(Request::post('ip'));
        if ($ip === null) {
            throw new HttpException(422, 'That is not a valid IPv4 or IPv6 address.');
        }
        $label = IpLabels::cleanLabel(Request::post('label'));
        $excluded = Request::post('excluded') === '1';

        (new IpLabels())->save($ip, $label, $excluded, time());
        Audit::record('ip.labelled', (int) $admin['admin_id'], (string) $admin['username'],
            $ip . ($label === '' ? '' : ' "' . $label . '"') . ($excluded ? ', excluded from stats' : ''));

        return Response::redirect('/admin/ips?done=saved');
    }

    public function delete(): Response
    {
        $admin = Guard::require('owner');

        $ip = IpLabels::normalize(Request::post('ip'));
        if ($ip === null || !(new IpLabels())->delete($ip)) {
            throw new HttpException(404);
        }
        Audit::record('ip.unlabelled', (int) $admin['admin_id'], (string) $admin['username'], $ip);

        return Response::redirect('/admin/ips?done=removed');
    }
}
