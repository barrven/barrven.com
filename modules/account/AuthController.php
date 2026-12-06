<?php

declare(strict_types=1);

namespace Modules\Account;

use Core\HttpException;
use Core\Log;
use Core\Mailer;
use Core\Request;
use Core\Response;
use Core\Turnstile;
use Core\View;

/**
 * Site accounts, shared by the tier list and the quiz: sign up (confirmed with
 * a code emailed to the address), log in, log out, and password reset by email.
 * Sign-up, login and "forgot password" are protected by Cloudflare Turnstile.
 *
 * Every page takes ?next=/path (a hidden field on POST) and goes back there
 * when done; Auth::safeNext() keeps it on this site.
 */
final class AuthController
{
    private const MAX_FAILURES = 5;          // wrong passwords in a row before a lockout
    private const LOCK_SECONDS = 900;        // 15 minutes
    private const RESET_TTL = 3600;          // reset links last an hour
    private const RESET_COOLDOWN = 60;       // at most one reset email a minute per account
    private const MIN_PASSWORD = 8;
    private const MAX_PASSWORD = 72;         // bcrypt only uses the first 72 bytes

    public const CODE_TTL = 900;             // a sign-up code lasts 15 minutes
    public const CODE_ATTEMPTS = 5;          // wrong codes before that code stops working
    public const CODE_COOLDOWN = 60;         // at most one code email a minute per sign-up or address
    public const CODE_SENDS = 3;             // codes per sign-up (the first and two resends); then start again

    private const SIGNUP_KEY = 'account_signup';   // session: the pending sign-up's id and where to go after
    private const FLASH_KEY = 'account_flash';

    private Store $store;

    public function __construct(?Store $store = null)
    {
        $this->store = $store ?? new Store();
    }

    // ---- Login ----

    public function loginForm(array $params = [], ?string $error = null, string $username = ''): Response
    {
        if (Auth::user() !== null) {
            return Response::redirect($this->next());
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
            Turnstile::verify(Request::post('cf-turnstile-response'), 'account');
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

        Auth::signIn($userId, (string) $user['username']);
        AuditLog::info("Login: '" . AuditLog::clean((string) $user['username']) . "' (user $userId)");

        return Response::redirect($this->next());
    }

    public function logout(): Response
    {
        $user = Auth::user();
        if ($user !== null) {
            AuditLog::info("Logout: '" . AuditLog::clean($user['username']) . "' (user {$user['id']})");
        }
        Auth::signOut();

        return Response::redirect($this->next());
    }

    // ---- Sign-up, step 1: details ----

    public function registerForm(array $params = [], ?string $error = null, string $username = '', string $email = ''): Response
    {
        if (Auth::user() !== null) {
            return Response::redirect($this->next());
        }

        return $this->page('register', 'Create an account', ['error' => $error, 'username' => $username, 'email' => $email]);
    }

    /** Checks the details and emails a code. The account is created only once the code is entered (verify()). */
    public function register(): Response
    {
        $username = Request::post('username');
        $email = strtolower(Request::post('email'));
        $password = $this->raw('password');

        $error = $this->validateUsername($username)
            ?? $this->validateEmail($email)
            ?? $this->validatePassword($password, $this->raw('password2'))
            ?? $this->mailUnavailable();
        if ($error === null) {
            try {
                Turnstile::verify(Request::post('cf-turnstile-response'), 'account');
            } catch (HttpException $e) {
                $error = $e->getMessage();
            }
        }
        if ($error !== null) {
            return $this->fail('registerForm', $error, $username, $email);
        }

        $existing = $this->store->findUserByName($username);
        // A pre-password, username-only account can be claimed once by giving it an email and password.
        $claimId = $existing !== null && $existing['password_hash'] === null ? (int) $existing['user_id'] : null;

        if ($existing !== null && $claimId === null) {
            return $this->fail('registerForm', 'That username is already taken.', $username, $email);
        }
        if ($this->store->findUserByEmail($email) !== null) {
            return $this->fail('registerForm', 'An account with that email already exists. Try logging in or resetting your password.', $username, $email);
        }
        $lastSent = $this->store->lastCodeSentTo($email);
        if ($lastSent !== null && $lastSent > time() - self::CODE_COOLDOWN) {
            return $this->fail('registerForm', 'A code was just sent to that address. Wait a minute before asking for another.', $username, $email);
        }

        $code = SignupCode::generate();
        $signupId = $this->store->createSignup(
            $existing !== null ? (string) $existing['username'] : $username,
            $email,
            password_hash($password, PASSWORD_DEFAULT),
            $claimId,
            SignupCode::hash($code),
            self::CODE_TTL,
        );

        if (!$this->sendCode($email, $username, $code)) {
            $this->store->deleteSignup($signupId);
            return $this->fail('registerForm', 'The email with your code could not be sent. Check the address and try again.', $username, $email);
        }

        $_SESSION[self::SIGNUP_KEY] = ['id' => $signupId, 'next' => $this->next()];
        AuditLog::info("Sign-up code sent: '" . AuditLog::clean($username) . "' (sign-up $signupId)");

        return Response::redirect('/account/verify');
    }

    // ---- Sign-up, step 2: the emailed code ----

    public function verifyForm(array $params = [], ?string $error = null): Response
    {
        $signup = $this->pendingSignup();
        if ($signup === null) {
            return $this->signupGone();
        }

        return $this->page('verify', 'Check your email', [
            'error' => $error,
            'notice' => $this->flash(),
            'email' => (string) $signup['email'],
            'canResend' => (int) $signup['sends'] < self::CODE_SENDS,
            'next' => Auth::safeNext($_SESSION[self::SIGNUP_KEY]['next'] ?? null),
        ]);
    }

    public function verify(): Response
    {
        $signup = $this->pendingSignup();
        if ($signup === null) {
            return $this->signupGone(422);
        }
        $signupId = (int) $signup['signup_id'];

        $code = SignupCode::normalize(Request::post('code'));
        if ($code === null) {
            return $this->fail('verifyForm', 'Enter the ' . SignupCode::LENGTH . '-digit code from the email.');
        }
        if ((int) $signup['expires_at'] < time()) {
            return $this->fail('verifyForm', 'That code has expired. Send a new one below.');
        }
        $attempts = (int) $signup['attempts'];
        if ($attempts >= self::CODE_ATTEMPTS) {
            return $this->fail('verifyForm', 'Too many wrong codes. Send a new one below.');
        }
        if (!SignupCode::matches($code, (string) $signup['code_hash'])) {
            $this->store->recordWrongCode($signupId);
            AuditLog::info("Wrong sign-up code (sign-up $signupId)");
            $left = self::CODE_ATTEMPTS - $attempts - 1;
            return $this->fail('verifyForm', $left > 0
                ? "That code isn't right. You can try $left more " . ($left === 1 ? 'time.' : 'times.')
                : "That code isn't right, and that was the last try for it. Send a new one below.");
        }

        $username = (string) $signup['username'];
        $email = (string) $signup['email'];
        try {
            if ($signup['claim_user_id'] !== null) {
                $userId = (int) $signup['claim_user_id'];
                if (!$this->store->claimUser($userId, $email, (string) $signup['password_hash'])) {
                    return $this->restartSignup('Someone else claimed that username while you were signing up. Please choose another.', '', $email);
                }
                AuditLog::info("Existing username claimed with password: '" . AuditLog::clean($username) . "' (user $userId)");
            } else {
                $userId = $this->store->createUser($username, $email, (string) $signup['password_hash']);
                AuditLog::info("New account created: '" . AuditLog::clean($username) . "' (user $userId)");
            }
        } catch (\PDOException $e) {
            // Someone else finished signing up with the same username or email first.
            if ($this->store->findUserByEmail($email) !== null) {
                return $this->restartSignup('An account with that email already exists. Try logging in or resetting your password.', $username, $email);
            }
            if ($this->store->findUserByName($username) !== null) {
                return $this->restartSignup('Someone else took that username while you were signing up. Please choose another.', '', $email);
            }
            throw $e;
        }

        $next = Auth::safeNext($_SESSION[self::SIGNUP_KEY]['next'] ?? null);
        $this->store->deleteSignup($signupId);
        unset($_SESSION[self::SIGNUP_KEY]);
        Auth::signIn($userId, $username);

        return Response::redirect($next);
    }

    public function resendCode(): Response
    {
        $signup = $this->pendingSignup();
        if ($signup === null) {
            return $this->signupGone(422);
        }
        if ((int) $signup['sends'] >= self::CODE_SENDS) {
            return $this->fail('verifyForm', 'No more codes can be sent for this sign-up. Start again to get a new one.');
        }
        if ((int) $signup['sent_at'] > time() - self::CODE_COOLDOWN) {
            return $this->fail('verifyForm', 'A code was sent less than a minute ago. Wait a moment before asking for another.');
        }
        $error = $this->mailUnavailable();
        if ($error !== null) {
            return $this->fail('verifyForm', $error);
        }

        $code = SignupCode::generate();
        $signupId = (int) $signup['signup_id'];
        $this->store->replaceCode($signupId, SignupCode::hash($code), self::CODE_TTL);
        if (!$this->sendCode((string) $signup['email'], (string) $signup['username'], $code)) {
            return $this->fail('verifyForm', 'The email could not be sent. Try again in a minute.');
        }
        AuditLog::info("Sign-up code resent (sign-up $signupId)");

        $_SESSION[self::FLASH_KEY] = 'A new code is on its way. Codes sent before it no longer work.';

        return Response::redirect('/account/verify');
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
            Turnstile::verify(Request::post('cf-turnstile-response'), 'account');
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
            return $this->badResetLink();
        }

        return $this->page('reset', 'Choose a new password', ['error' => null, 'token' => $token]);
    }

    public function reset(): Response
    {
        $token = Request::post('token');
        $userId = $this->userIdForToken($token);
        if ($userId === null) {
            return $this->badResetLink();
        }

        $error = $this->validatePassword($this->raw('password'), $this->raw('password2'));
        if ($error !== null) {
            $response = $this->page('reset', 'Choose a new password', ['error' => $error, 'token' => $token]);
            $response->status = 422;
            return $response;
        }

        $this->store->setPassword($userId, password_hash($this->raw('password'), PASSWORD_DEFAULT));
        AuditLog::info("Password reset completed (user $userId)");

        $_SESSION[self::FLASH_KEY] = 'Your password was changed. Please log in.';

        return Response::redirect('/account/login');
    }

    // ---- Helpers ----

    /** The sign-up this browser started, if it still exists. */
    private function pendingSignup(): ?array
    {
        $id = $_SESSION[self::SIGNUP_KEY]['id'] ?? null;

        return is_int($id) ? $this->store->signup($id) : null;
    }

    /** No sign-up in progress (finished, replaced, or cleared after expiring): back to step 1. */
    private function signupGone(int $status = 200): Response
    {
        unset($_SESSION[self::SIGNUP_KEY]);
        $response = $this->registerForm([], 'Your sign-up has expired or was replaced by a newer one. Please start again.');
        $response->status = $status;

        return $response;
    }

    /** The code was right but the account can't be made as asked: drop the sign-up and show step 1. */
    private function restartSignup(string $error, string $username, string $email): Response
    {
        $id = $_SESSION[self::SIGNUP_KEY]['id'] ?? null;
        if (is_int($id)) {
            $this->store->deleteSignup($id);
        }
        unset($_SESSION[self::SIGNUP_KEY]);

        return $this->fail('registerForm', $error, $username, $email);
    }

    /** An error message when sign-up codes can't be emailed, or null when they can. */
    private function mailUnavailable(): ?string
    {
        if (Mailer::isConfigured() || APP_ENV !== 'production') {
            return null;
        }
        Log::error('Sign-up: SMTP_HOST, SMTP_USERNAME and SMTP_PASSWORD must be set to email codes.', 'account');

        return 'Sign-up is not available right now. Please try again later.';
    }

    private function sendCode(string $email, string $username, string $code): bool
    {
        if (!Mailer::isConfigured()) {
            // Only outside production (mailUnavailable() refuses there), so sign-up can be tried locally.
            Log::info("Sign-up code for '" . AuditLog::clean($username) . "': $code (SMTP is not configured, so it is logged instead of emailed)", 'account');
            return true;
        }

        $minutes = intdiv(self::CODE_TTL, 60);
        $body = "Hi $username,\n\n"
            . "Enter this code on barrven.com to finish creating your account:\n\n"
            . "$code\n\n"
            . "It expires in $minutes minutes. If you didn't try to sign up, ignore this email and no account will be created.\n";

        try {
            Mailer::send($email, 'Your barrven.com sign-up code', $body);
            return true;
        } catch (\Throwable $e) {
            Log::error('Sign-up code email failed: ' . $e->getMessage(), 'account');
            return false;
        }
    }

    private function sendResetEmail(array $user, string $email): void
    {
        $token = bin2hex(random_bytes(32));
        $this->store->createReset((int) $user['user_id'], hash('sha256', $token), self::RESET_TTL);

        if (!Mailer::isConfigured()) {
            Log::error('Password reset: SMTP_HOST, SMTP_USERNAME and SMTP_PASSWORD must be set.', 'account');
            return;
        }

        $link = (APP_URL !== '' ? APP_URL : (Request::isHttps() ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'barrven.com'))
            . '/account/reset?token=' . $token;
        $body = "Hi {$user['username']},\n\n"
            . "Someone asked to reset the password for your barrven.com account (the one you use for the "
            . "Tier List Maker and Infini Quiz). Use this link within an hour to choose a new one:\n\n$link\n\n"
            . "If that wasn't you, ignore this email and your password stays the same.\n";

        try {
            Mailer::send($email, 'Reset your barrven.com password', $body);
            AuditLog::info("Password reset email sent (user {$user['user_id']})");
        } catch (\Throwable $e) {
            Log::error('Password reset email failed: ' . $e->getMessage(), 'account');
        }
    }

    private function badResetLink(): Response
    {
        return $this->page('forgot', 'Reset your password', [
            'error' => 'That reset link is invalid or has expired. Request a new one below.',
            'email' => '',
            'sent' => false,
        ]);
    }

    private function userIdForToken(string $token): ?int
    {
        return preg_match('/^[a-f0-9]{64}$/', $token) ? $this->store->userIdForReset(hash('sha256', $token)) : null;
    }

    /** Where to go afterwards: the form's hidden "next" field, else ?next=, else the homepage. */
    private function next(): string
    {
        return Auth::safeNext($_POST['next'] ?? $_GET['next'] ?? null);
    }

    /** Passwords are not trimmed. */
    private function raw(string $key): string
    {
        $value = $_POST[$key] ?? '';

        return is_string($value) ? $value : '';
    }

    private function flash(): ?string
    {
        $notice = $_SESSION[self::FLASH_KEY] ?? null;
        unset($_SESSION[self::FLASH_KEY]);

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
        return View::page('account', $view, $vars + ['next' => $this->next()], [
            'title' => $title,
            'styles' => ['account/account.css'],
            'scripts' => ['account/auth.js'],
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
