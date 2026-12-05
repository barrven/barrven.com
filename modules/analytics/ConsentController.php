<?php

declare(strict_types=1);

namespace Modules\Analytics;

use Core\ClientIp;
use Core\Consent;
use Core\HttpException;
use Core\Log;
use Core\Request;
use Core\Response;

/**
 * POST /consent: the cookie banner's Accept / Reject (choice=granted|denied).
 * consent.js posts it with fetch and gets 204; without JavaScript the banner
 * is a plain form and this redirects back to the page it was on.
 */
final class ConsentController
{
    public function save(): Response
    {
        $choice = Request::post('choice');
        if ($choice !== 'granted' && $choice !== 'denied') {
            throw new HttpException(400, 'Choose Accept or Reject.');
        }

        Consent::save($choice === 'granted');
        if ($choice === 'granted') {
            $this->adoptToday();
        }

        return Request::wantsJson()
            ? new Response('', 204, ['Cache-Control' => 'no-store'])
            : Response::redirect(Request::post('return', '/'));
    }

    /** Today's anonymous views from this browser become the consented visitor's. */
    private function adoptToday(): void
    {
        $userAgent = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
        $visitorId = Consent::visitorId();
        if ($visitorId === null || isset($_SESSION['admin']) || UserAgent::isBot($userAgent)) {
            return;
        }

        try {
            $now = time();
            $day = date('Y-m-d', $now);
            $ip = ClientIp::resolve($_SERVER);
            $store = new Store();
            $store->adopt($store->visitorHash($ip, $userAgent, $day, $now), Store::consentedVisitor($visitorId), $day, $ip, mb_substr($userAgent, 0, 500));
        } catch (\Throwable $e) {
            Log::error('Could not link today\'s views to a consenting visitor: ' . $e->getMessage(), 'analytics');
        }
    }
}
