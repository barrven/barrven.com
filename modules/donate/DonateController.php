<?php

declare(strict_types=1);

namespace Modules\Donate;

use Core\ClientIp;
use Core\HttpException;
use Core\Log;
use Core\Request;
use Core\Response;
use Core\View;

/**
 * /donate: pick an amount, go to Stripe-hosted Checkout, come back to /donate/thanks.
 * POST /donate/webhook is Stripe calling us: it is exempt from the CSRF check
 * (Core\Security::CSRF_EXEMPT) and authenticates every call by its signature.
 */
final class DonateController
{
    /** Largest webhook body accepted (Stripe events are a few KB). */
    private const MAX_WEBHOOK_BYTES = 1_000_000;

    private const RETURN_KEY = 'donate_return';

    /**
     * Remember the page the donor came from (same-site Referer only, never a
     * /donate page) so the thank-you page's OK button can take them back.
     */
    private static function rememberReturn(): void
    {
        $referer = (string) ($_SERVER['HTTP_REFERER'] ?? '');
        $parts = parse_url($referer);
        $host = strtolower((string) preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')));
        if (!is_array($parts) || $host === '' || strtolower((string) ($parts['host'] ?? '')) !== $host) {
            return;
        }
        $path = (string) ($parts['path'] ?? '/');
        if (str_starts_with($path, '/donate')) {
            return;
        }
        $target = $path . (isset($parts['query']) ? '?' . $parts['query'] : '');
        if (self::safeReturn($target) !== null) {
            $_SESSION[self::RETURN_KEY] = $target;
        }
    }

    /** A site-relative path or null: never an absolute or protocol-relative URL. */
    private static function safeReturn(mixed $target): ?string
    {
        if (!is_string($target) || $target === '' || $target[0] !== '/' || str_starts_with($target, '//')
            || str_contains($target, '\\') || preg_match('/[\x00-\x1f\x7f]/', $target) === 1 || strlen($target) > 500) {
            return null;
        }

        return $target;
    }

    public function index(): Response
    {
        self::rememberReturn();

        return View::page('donate', 'index', [
            'min' => Donations::MIN_CENTS / 100,
            'max' => Donations::MAX_CENTS / 100,
            'available' => (string) getenv('STRIPE_SECRET_KEY') !== '',
        ], [
            'title' => 'Support this site',
            'description' => 'Say thanks for the free tools on barrven.com with a one-time or monthly donation. Payments are handled by Stripe.',
            'styles' => ['donate/donate.css'],
            'scripts' => ['donate/donate.js'],
        ]);
    }

    /**
     * POST /donate/checkout. The page's script sends JSON and gets {url}; a form
     * posted without JavaScript gets a page with a link instead, because the
     * CSP's form-action 'self' stops a form from being redirected to Stripe.
     */
    public function checkout(): Response
    {
        $json = str_contains(strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? '')), 'application/json');

        try {
            $input = $json ? Request::json() : $_POST;
            $requestKey = is_string($input['request_id'] ?? null) ? $input['request_id'] : '';
            $url = (new Donations(new Store(), StripeApi::fromEnv()))->start(
                $input,
                $requestKey,
                hash('sha256', ClientIp::resolve($_SERVER)),
                Request::baseUrl(),
            );
        } catch (HttpException $e) {
            return $this->fail($json, $e->getMessage() !== '' ? $e->getMessage() : 'Request refused.', $e->getCode() ?: 400);
        } catch (StripeUnavailable) {
            return $this->fail($json, 'Stripe is not answering right now. Please try again in a minute.', 503);
        } catch (\Throwable $e) {
            Log::error('Donation checkout failed: ' . $e->getMessage(), 'donate');

            return $this->fail($json, 'Something went wrong starting the donation. Please try again.', 500);
        }

        if ($json) {
            return Response::json(['url' => $url]);
        }

        return View::page('donate', 'continue', ['url' => $url], [
            'title' => 'Continue to Stripe',
            'robots' => 'noindex, nofollow',
        ])->withHeader('Cache-Control', 'no-store');
    }

    public function thanks(): Response
    {
        $store = new Store();
        $donation = null;
        $token = Request::query('t');
        if (preg_match('/^[a-f0-9]{32}$/', $token)) {
            $donation = $store->byToken($token);
        }

        // The webhook is the normal way a donation becomes "completed"; if it hasn't
        // arrived yet, ask Stripe directly so the donor isn't left guessing.
        if ($donation !== null && $donation['status'] === 'pending' && $donation['session_id'] !== null && (string) getenv('STRIPE_SECRET_KEY') !== '') {
            try {
                (new Donations($store, StripeApi::fromEnv()))->reconcile((string) $donation['session_id']);
                $donation = $store->byToken($token);
            } catch (\Throwable $e) {
                Log::error('Could not check a donation with Stripe: ' . $e->getMessage(), 'donate');
            }
        }

        return View::page('donate', 'thanks', [
            'donation' => $donation,
            'returnTo' => self::safeReturn($_SESSION[self::RETURN_KEY] ?? null) ?? '/',
        ], [
            'title' => 'Confirmation',
            'robots' => 'noindex, nofollow',
            'styles' => ['donate/donate.css'],
        ])->withHeader('Cache-Control', 'no-store');
    }

    public function webhook(): Response
    {
        $secret = (string) getenv('STRIPE_WEBHOOK_SECRET');
        if ($secret === '' || (string) getenv('STRIPE_SECRET_KEY') === '') {
            Log::error('Webhook received but STRIPE_WEBHOOK_SECRET or STRIPE_SECRET_KEY is not set.', 'donate');

            return Response::text('Not configured', 503);
        }

        $payload = (string) file_get_contents('php://input', false, null, 0, self::MAX_WEBHOOK_BYTES + 1);
        if (strlen($payload) > self::MAX_WEBHOOK_BYTES) {
            return Response::text('Too large', 413);
        }
        if (!Signature::valid($payload, (string) ($_SERVER['HTTP_STRIPE_SIGNATURE'] ?? ''), $secret)) {
            return Response::text('Bad signature', 400);
        }

        $event = json_decode($payload, true);
        if (!is_array($event)) {
            return Response::text('Bad payload', 400);
        }

        try {
            (new Donations(new Store(), StripeApi::fromEnv()))->handleEvent($event);
        } catch (HttpException $e) {
            return Response::text($e->getMessage(), $e->getCode() ?: 400);
        } catch (\Throwable $e) {
            // Not recorded as processed, so Stripe will deliver it again.
            Log::error('Webhook ' . (string) ($event['type'] ?? '?') . ' failed: ' . $e->getMessage(), 'donate');

            return Response::text('Try again', 500);
        }

        return Response::text('ok');
    }

    private function fail(bool $json, string $message, int $status): Response
    {
        if ($json) {
            return Response::json(['error' => $message], $status);
        }

        return View::page('donate', 'continue', ['url' => null, 'error' => $message], [
            'title' => 'Donation not started',
            'robots' => 'noindex, nofollow',
        ])->withHeader('Cache-Control', 'no-store');
    }
}
