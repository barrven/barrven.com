<?php

declare(strict_types=1);

namespace Modules\Tierlist;

use Core\HttpException;
use Core\Log;
use Core\Mailer;
use Core\Request;
use Core\Response;
use Core\Security;
use Core\Turnstile;
use Core\View;

/**
 * Tier List sign-in: register, log in, log out, and password reset by email.
 * Register, login and "forgot password" are protected by Cloudflare Turnstile.
 */
final class AuthController
{
    private const MAX_FAILURES = 5;          // wrong passwords in a row before a lockout
    private const LOCK_SECONDS = 900;        // 15 minutes
    private const RESET_TTL = 3600;          // reset links last an hour
    private const RESET_COOLDOWN = 60;       // at most one reset email a minute per account
    private const MIN_PASSWORD = 8;
    private const MAX_PASSWORD = 72;         // bcrypt only uses the first 72 bytes

    private Store $store;

    public function __construct()
    {
        $this->store = new Store();
    }

    // ---- Login ----

    public function loginForm(array $params = [], ?string $error = null, string $username = ''): Response
    {
        if ($this->signedIn()) {
            return Response::redirect('/tierlist');
        }

        return $this->page('login', 'Log in', ['error' => $error, 'username' => $username, 'notice' => $this->flash()]);
    }

    public function login(): Response
    {
        $username = Request::post('username');
        $password = $this->raw('password');

        // Cheap checks first, so a form that can't succeed doesn't use up a Turnstile token.
        if ($username === '' || $password === '') {
            return $this->fail('loginForm', 'Enter your username and password.', $username);
        }

        try {
            Turnstile::verify(Request::post('cf-turnstile-response'), 'tierlist');
        } catch (HttpException $e) {
            return $this->fail('loginForm', $e->getMessage(), $username);
        }

        $user = $this->store->findUserByName($username);
        $hash = $user['password_hash'] ?? null;

        if ($user !== null && (int) $user['locked_until'] > time()) {
            AuditLog::info("Login blocked (locked out): '" . AuditLog::clean($username) . "'");
            return $this->fail('loginForm', 'Too many failed attempts. Try again in a few minutes, or reset your password.', $username);
        }

        // Always run a hash check so timing doesn't reveal whether the username exists.
        $valid = password_verify($password, is_string($hash) ? $hash : self::dummyHash());

        if ($user === null || !is_string($hash) || !$valid) {
            if ($user !== null && is_string($hash)) {
                $this->store->recordFailedLogin((int) $user['user_id'], self::MAX_FAILURES, self::LOCK_SECONDS);
            }
            AuditLog::info("Login failed: '" . AuditLog::clean($username) . "'");
            return $this->fail('loginForm', 'Incorrect username or password.', $username);
        }

        $userId = (int) $user['user_id'];
        $this->store->clearFailedLogins($userId);
        if (password_needs_rehash($hash, PASSWORD_DEFAULT)) {
            $this->store->updatePasswordHash($userId, password_hash($password, PASSWORD_DEFAULT));
        }

        $this->signIn($userId, (string) $user['username']);
        AuditLog::info("Login: '" . AuditLog::clean((string) $user['username']) . "' (user $userId)");

        return Response::redirect('/tierlist');
    }

    public function logout(): Response
    {
        $user = $_SESSION['tierlist_user'] ?? null;
        if (is_array($user)) {
            AuditLog::info("Logout: '" . AuditLog::clean((string) $user['username']) . "' (user " . (int) $user['id'] . ')');
        }
        unset($_SESSION['tierlist_user']);
        Security::regenerateSession();

        return Response::redirect('/tierlist/login');
    }

    // ---- Registration ----

    public function registerForm(array $params = [], ?string $error = null, string $username = '', string $email = ''): Response
    {
        if ($this->signedIn()) {
            return Response::redirect('/tierlist');
        }

        return $this->page('register', 'Create an account', ['error' => $error, 'username' => $username, 'email' => $email]);
    }

    public function register(): Response
    {
        $username = Request::post('username');
        $email = strtolower(Request::post('email'));
        $password = $this->raw('password');

        $error = $this->validateUsername($username)
            ?? $this->validateEmail($email)
            ?? $this->validatePassword($password, $this->raw('password2'));
        if ($error === null) {
            try {
                Turnstile::verify(Request::post('cf-turnstile-response'), 'tierlist');
            } catch (HttpException $e) {
                $error = $e->getMessage();
            }
        }
        if ($error !== null) {
            return $this->fail('registerForm', $error, $username, $email);
        }

        $existing = $this->store->findUserByName($username);
        // A pre-password, username-only account can be claimed once by giving it an email and password.
        $claiming = $existing !== null && $existing['password_hash'] === null;

        if ($existing !== null && !$claiming) {
            return $this->fail('registerForm', 'That username is already taken.', $username, $email);
        }
        if ($this->store->findUserByEmail($email) !== null) {
            return $this->fail('registerForm', 'An account with that email already exists. Try logging in or resetting your password.', $username, $email);
        }

        $hash = password_hash($password, PASSWORD_DEFAULT);
        if ($claiming) {
            $userId = (int) $existing['user_id'];
            $username = (string) $existing['username'];
            $this->store->claimUser($userId, $email, $hash);
            AuditLog::info("Existing username claimed with password: '" . AuditLog::clean($username) . "' (user $userId)");
        } else {
            $userId = $this->store->createUser($username, $email, $hash);
            AuditLog::info("New username created: '" . AuditLog::clean($username) . "' (user $userId)");
        }

        $this->signIn($userId, $username);

        return Response::redirect('/tierlist');
    }

    // ---- Password reset ----

    public function forgotForm(array $params = [], ?string $error = null, string $email = ''): Response
    {
        return $this->page('forgot', 'Reset your password', ['error' => $error, 'email' => $email, 'sent' => false]);
    }

    public function forgot(): Response
    {
        $email = strtolower(Request::post('email'));

        // Format check first, so a typo doesn't use up a Turnstile token. It says
        // nothing about whether an account exists.
        $error = $this->validateEmail($email);
        if ($error !== null) {
            return $this->fail('forgotForm', $error, $email);
        }

        try {
            Turnstile::verify(Request::post('cf-turnstile-response'), 'tierlist');
        } catch (HttpException $e) {
            return $this->fail('forgotForm', $e->getMessage(), $email);
        }

        $user = $this->store->findUserByEmail($email);
        if ($user !== null && !$this->store->recentResetExists((int) $user['user_id'], self::RESET_COOLDOWN)) {
            $this->sendResetEmail($user, $email);
        } elseif ($user === null) {
            AuditLog::info("Password reset requested for unknown email '" . AuditLog::clean($email) . "'");
        }

        // Same answer whether or not the email exists, so this can't be used to find accounts.
        return $this->page('forgot', 'Reset your password', ['error' => null, 'email' => $email, 'sent' => true]);
    }

    public function resetForm(): Response
    {
        $token = (string) ($_GET['token'] ?? '');
        if ($this->userIdForToken($token) === null) {
            return $this->page('forgot', 'Reset your password', [
                'error' => 'That reset link is invalid or has expired. Request a new one below.',
                'email' => '',
                'sent' => false,
            ]);
        }

        return $this->page('reset', 'Choose a new password', ['error' => null, 'token' => $token]);
    }

    public function reset(): Response
    {
        $token = Request::post('token');
        $userId = $this->userIdForToken($token);
        if ($userId === null) {
            return $this->page('forgot', 'Reset your password', [
                'error' => 'That reset link is invalid or has expired. Request a new one below.',
                'email' => '',
                'sent' => false,
            ]);
        }

        $error = $this->validatePassword($this->raw('password'), $this->raw('password2'));
        if ($error !== null) {
            $response = $this->page('reset', 'Choose a new password', ['error' => $error, 'token' => $token]);
            $response->status = 422;
            return $response;
        }

        $this->store->setPassword($userId, password_hash($this->raw('password'), PASSWORD_DEFAULT));
        AuditLog::info("Password reset completed (user $userId)");

        $_SESSION['tierlist_flash'] = 'Your password was changed. Please log in.';

        return Response::redirect('/tierlist/login');
    }

    // ---- Helpers ----

    private function sendResetEmail(array $user, string $email): void
    {
        $token = bin2hex(random_bytes(32));
        $this->store->createReset((int) $user['user_id'], hash('sha256', $token), self::RESET_TTL);

        if (!Mailer::isConfigured()) {
            Log::error('Password reset: SMTP_HOST, SMTP_USERNAME and SMTP_PASSWORD must be set.', 'tierlist');
            return;
        }

        $link = (APP_URL !== '' ? APP_URL : (Request::isHttps() ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'barrven.com'))
            . '/tierlist/reset?token=' . $token;
        $body = "Hi {$user['username']},\n\n"
            . "Someone asked to reset the password for your Tier List Maker account. "
            . "Use this link within an hour to choose a new one:\n\n$link\n\n"
            . "If that wasn't you, ignore this email and your password stays the same.\n";

        try {
            Mailer::send($email, 'Reset your Tier List Maker password', $body);
            AuditLog::info("Password reset email sent (user {$user['user_id']})");
        } catch (\Throwable $e) {
            Log::error('Password reset email failed: ' . $e->getMessage(), 'tierlist');
        }
    }

    private function userIdForToken(string $token): ?int
    {
        return preg_match('/^[a-f0-9]{64}$/', $token) ? $this->store->userIdForReset(hash('sha256', $token)) : null;
    }

    /** Passwords are not trimmed. */
    private function raw(string $key): string
    {
        $value = $_POST[$key] ?? '';

        return is_string($value) ? $value : '';
    }

    private function signIn(int $userId, string $username): void
    {
        Security::regenerateSession();
        $_SESSION['tierlist_user'] = ['id' => $userId, 'username' => $username];
    }

    private function signedIn(): bool
    {
        $user = $_SESSION['tierlist_user'] ?? null;

        return is_array($user) && isset($user['id'], $user['username']);
    }

    private function flash(): ?string
    {
        $notice = $_SESSION['tierlist_flash'] ?? null;
        unset($_SESSION['tierlist_flash']);

        return is_string($notice) ? $notice : null;
    }

    private function fail(string $method, string $error, string ...$values): Response
    {
        $response = $this->$method([], $error, ...$values);
        $response->status = 422;

        return $response;
    }

    /** A valid bcrypt hash of a random value, to spend equal time on unknown usernames. */
    private static function dummyHash(): string
    {
        static $hash = null;

        return $hash ??= password_hash('not-a-real-password', PASSWORD_DEFAULT);
    }

    private function page(string $view, string $title, array $vars): Response
    {
        return View::page('tierlist', $view, $vars, [
            'title' => $title,
            'styles' => ['tierlist/tierlist.css'],
            'scripts' => ['tierlist/auth.js'],
        ]);
    }

    private function validateUsername(string $username): ?string
    {
        if (strlen($username) < 3 || strlen($username) > 30) {
            return 'Username must be between 3 and 30 characters.';
        }
        if (!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_-]*$/', $username)) {
            return 'Username can only contain letters, numbers, underscores, and hyphens, and must start with a letter or number.';
        }

        return null;
    }

    private function validateEmail(string $email): ?string
    {
        if (strlen($email) > 200 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return 'Please enter a valid email address.';
        }

        return null;
    }

    private function validatePassword(string $password, string $confirm): ?string
    {
        if (strlen($password) < self::MIN_PASSWORD || strlen($password) > self::MAX_PASSWORD) {
            return 'Password must be between ' . self::MIN_PASSWORD . ' and ' . self::MAX_PASSWORD . ' characters.';
        }
        if ($password !== $confirm) {
            return 'The two passwords do not match.';
        }

        return null;
    }
}
