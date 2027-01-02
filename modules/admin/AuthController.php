<?php

declare(strict_types=1);

namespace Modules\Admin;

use Core\Request;
use Core\Response;
use Core\Security;
use Core\View;

/** Admin sign-in: password first, then a 6-digit authenticator code. Sign-out. */
final class AuthController
{
    private const MAX_FAILURES = 5;      // wrong passwords or codes in a row before a lockout
    private const LOCK_SECONDS = 900;    // 15 minutes
    private const GENERIC_ERROR = 'Incorrect username or password, or the account is temporarily locked.';

    private Store $store;

    public function __construct()
    {
        $this->store = new Store();
    }

    public function loginForm(array $params = [], ?string $error = null, string $username = ''): Response
    {
        if (Guard::current() !== null) {
            return Response::redirect('/admin');
        }

        return self::page('login', 'Admin sign-in', ['error' => $error, 'username' => $username]);
    }

    public function login(): Response
    {
        $username = Request::post('username');
        $password = (string) (is_string($_POST['password'] ?? null) ? $_POST['password'] : '');

        $admin = $this->store->findByUsername($username);
        $hash = $admin['password_hash'] ?? null;
        $locked = $admin !== null && (int) $admin['locked_until'] > time();

        // Always run a hash check so timing doesn't reveal whether the username exists.
        $valid = password_verify($password, is_string($hash) ? $hash : self::dummyHash());

        if ($admin === null || $locked || (int) $admin['disabled'] === 1 || !$valid) {
            if ($admin !== null && !$locked && !$valid) {
                $this->store->recordFailure((int) $admin['admin_id'], self::MAX_FAILURES, self::LOCK_SECONDS);
            }
            Audit::record($locked ? 'login.blocked' : 'login.failed', $admin !== null ? (int) $admin['admin_id'] : null, $username);

            return $this->fail($username, self::GENERIC_ERROR);
        }

        if (password_needs_rehash((string) $hash, PASSWORD_DEFAULT)) {
            $this->store->updatePasswordHash((int) $admin['admin_id'], password_hash($password, PASSWORD_DEFAULT));
        }

        // Password is right; the session isn't an admin session until the 2FA code is too.
        Security::regenerateSession();
        $_SESSION['admin_pending'] = [
            'id' => (int) $admin['admin_id'],
            'at' => time(),
            'remember' => Request::post('remember') === '1',
        ];

        return Response::redirect('/admin/2fa');
    }

    public function codeForm(array $params = [], ?string $error = null): Response
    {
        if (Guard::pending() === null) {
            return Response::redirect('/admin/login');
        }

        return self::page('code', 'Enter your code', ['error' => $error]);
    }

    public function code(): Response
    {
        $admin = Guard::pending();
        if ($admin === null) {
            return Response::redirect('/admin/login');
        }

        $id = (int) $admin['admin_id'];
        $username = (string) $admin['username'];

        if ((int) $admin['locked_until'] > time()) {
            unset($_SESSION['admin_pending']);
            Audit::record('2fa.blocked', $id, $username);

            return $this->fail($username, self::GENERIC_ERROR);
        }

        $step = Totp::verify((string) $admin['totp_secret'], Request::post('code'), (int) $admin['totp_last_step']);

        if ($step === null) {
            $this->store->recordFailure($id, self::MAX_FAILURES, self::LOCK_SECONDS);
            Audit::record('2fa.failed', $id, $username);

            $fresh = $this->store->findById($id);
            if ($fresh !== null && (int) $fresh['locked_until'] > time()) {
                unset($_SESSION['admin_pending']);

                return $this->fail($username, self::GENERIC_ERROR);
            }

            $response = $this->codeForm([], 'That code is not right. Check your authenticator app and try again.');
            $response->status = 422;

            return $response;
        }

        $this->store->recordLogin($id, $step);

        $remember = ($_SESSION['admin_pending']['remember'] ?? false) === true;

        Security::regenerateSession();
        unset($_SESSION['admin_pending']);
        $now = time();
        $_SESSION['admin'] = Guard::newSession($admin, $now, $remember ? Devices::remember($this->store, $id) : null);
        Security::keepSession('admin', $now);

        Audit::record('login', $id, $username, $remember ? 'remembered for ' . Devices::DAYS . ' days' : '');

        return Response::redirect('/admin');
    }

    public function logout(): Response
    {
        $admin = Guard::current();
        if ($admin !== null) {
            Audit::record('logout', (int) $admin['admin_id'], (string) $admin['username']);
        }

        // Signing out also forgets this browser, or the cookie would sign it straight back in.
        Devices::forgetCurrent($this->store);

        unset($_SESSION['admin'], $_SESSION['admin_pending']);
        Security::releaseSession('admin');
        Security::regenerateSession();

        return Response::redirect('/admin/login');
    }

    /** Shared by every admin page: private, never cached, never indexed. */
    /** @param list<string> $scripts extra scripts under public/assets */
    public static function page(string $view, string $title, array $vars = [], array $scripts = []): Response
    {
        return View::page('admin', $view, $vars, [
            'title' => $title,
            'styles' => ['admin/admin.css'],
            'scripts' => $scripts,
        ])
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    private function fail(string $username, string $error): Response
    {
        $response = $this->loginForm([], $error, $username);
        $response->status = 422;

        return $response;
    }

    /** A valid bcrypt hash of a random value, to spend equal time on unknown usernames. */
    private static function dummyHash(): string
    {
        static $hash = null;

        return $hash ??= password_hash('not-a-real-password', PASSWORD_DEFAULT);
    }
}
