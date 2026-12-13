<?php

declare(strict_types=1);

namespace Modules\Account;

use Core\Log;
use Core\Mailer;
use Core\Request;
use Core\Response;
use Core\View;

/**
 * The signed-in account's own settings: see the account details, change the
 * password or the email (the new address must confirm with an emailed code), sign out of
 * every browser, and delete the account. Every action needs a signed-in
 * account (anyone else is sent to log in and back), and acts only on that account.
 */
final class SettingsController
{
    private const MAX_FAILURES = 5;      // wrong current passwords in a row before the same lockout as sign-in
    private const LOCK_SECONDS = 900;
    private const MIN_PASSWORD = 8;
    private const MAX_PASSWORD = 72;     // bcrypt only uses the first 72 bytes
    private const FLASH_KEY = 'account_settings_flash';

    public const CODE_TTL = AuthController::CODE_TTL;
    public const CODE_ATTEMPTS = AuthController::CODE_ATTEMPTS;
    public const CODE_COOLDOWN = AuthController::CODE_COOLDOWN;

    private Store $store;
    private AccountDeleter $deleter;
    /** @var callable(int): bool */
    private $hasSubscription;

    /**
     * @param callable(int): bool|null $hasSubscription whether an account still has a subscription we
     *        must not abandon (tests pass one); by default it asks the billing module
     */
    public function __construct(?Store $store = null, ?AccountDeleter $deleter = null, ?callable $hasSubscription = null)
    {
        $this->store = $store ?? new Store();
        $this->deleter = $deleter ?? AccountDeleter::forSite($this->store);
        $this->hasSubscription = $hasSubscription
            ?? static fn (int $userId): bool => (new \Modules\Billing\Store())->activeFor($userId) !== null;
    }

    public function show(array $params = [], ?string $error = null): Response
    {
        $user = Auth::user($this->store);
        if ($user === null) {
            return Response::redirect(Auth::loginUrl('/account/settings'));
        }

        $notice = $_SESSION[self::FLASH_KEY] ?? null;
        unset($_SESSION[self::FLASH_KEY]);

        $response = $this->page($user, is_string($notice) ? $notice : null, $error);
        $response->headers['Cache-Control'] = 'no-store';

        return $response;
    }

    public function changePassword(): Response
    {
        $user = Auth::user($this->store);
        if ($user === null) {
            return Response::redirect(Auth::loginUrl('/account/settings'));
        }

        $current = $this->raw('current');
        $new = $this->raw('password');

        $refused = $this->checkPassword($user['id'], $current);
        if ($refused !== null) {
            return $this->fail($refused);
        }
        if (strlen($new) < self::MIN_PASSWORD || strlen($new) > self::MAX_PASSWORD) {
            return $this->fail('The new password must be between ' . self::MIN_PASSWORD . ' and ' . self::MAX_PASSWORD . ' characters.');
        }
        if ($new !== $this->raw('password2')) {
            return $this->fail('The two new passwords do not match.');
        }
        if ($new === $current) {
            return $this->fail('Choose a password different from the current one.');
        }

        $this->store->changePassword($user['id'], password_hash($new, PASSWORD_DEFAULT));
        AuditLog::info("Password changed: user {$user['id']}");

        // The version moved on, which signed out every browser, this one included: sign this one back in.
        $fresh = $this->store->findUserById($user['id']);
        Auth::signIn($user['id'], (int) ($fresh['session_version'] ?? 0), time());
        $_SESSION[self::FLASH_KEY] = 'Your password was changed. Every other browser was signed out.';

        return Response::redirect('/account/settings');
    }

    public function signOutEverywhere(): Response
    {
        $user = Auth::user($this->store);
        if ($user === null) {
            return Response::redirect(Auth::loginUrl('/account/settings'));
        }

        $this->store->signOutEverywhere($user['id']);
        AuditLog::info("Signed out everywhere: user {$user['id']}");
        Auth::signOut();
        $_SESSION['account_flash'] = 'You were signed out of every browser. Log in again to continue.';

        return Response::redirect('/account/login');
    }

    // ---- Change email ----

    /** Step 1: the current password and the new address; a code goes to the NEW address. */
    public function changeEmail(): Response
    {
        $user = Auth::user($this->store);
        if ($user === null) {
            return Response::redirect(Auth::loginUrl('/account/settings'));
        }

        $refused = $this->checkPassword($user['id'], $this->raw('current'));
        if ($refused !== null) {
            return $this->fail($refused);
        }

        $email = trim(Request::post('email'));
        if (strlen($email) > 200 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return $this->fail('Please enter a valid email address.');
        }
        $account = $this->store->findUserById($user['id']);
        if (strtolower($email) === strtolower((string) ($account['email'] ?? ''))) {
            return $this->fail('That is already your email address.');
        }
        if ($this->store->emailTakenByOther($email, $user['id'])) {
            return $this->fail('An account with that email already exists.');
        }
        $pending = $this->store->emailChange($user['id']);
        if ($pending !== null && time() - $pending['sent_at'] < self::CODE_COOLDOWN) {
            return $this->fail('A code was just sent. Wait a minute before asking for another.');
        }
        if (Mailer::isConfigured() === false && APP_ENV === 'production') {
            Log::error('Email change: SMTP_HOST, SMTP_USERNAME and SMTP_PASSWORD must be set to email codes.', 'account');

            return $this->fail('Changing your email is not available right now. Please try again later.');
        }

        $code = SignupCode::generate();
        $this->store->startEmailChange($user['id'], $email, SignupCode::hash($code), self::CODE_TTL);
        if (!$this->sendEmailCode($email, $user['username'], $code)) {
            $this->store->cancelEmailChange($user['id']);

            return $this->fail('We could not send the code. Please try again in a few minutes.');
        }
        AuditLog::info("Email change started: user {$user['id']}");

        return Response::redirect('/account/settings/email');
    }

    /** Step 2: the page that asks for the code sent to the new address. */
    public function emailForm(array $params = [], ?string $error = null): Response
    {
        $user = Auth::user($this->store);
        if ($user === null) {
            return Response::redirect(Auth::loginUrl('/account/settings/email'));
        }
        $pending = $this->store->emailChange($user['id']);
        if ($pending === null) {
            return Response::redirect('/account/settings');
        }

        $response = View::page('account', 'email', ['email' => $pending['new_email'], 'error' => $error], [
            'title' => 'Confirm your new email',
            'styles' => ['account/account.css'],
        ]);
        $response->headers['Cache-Control'] = 'no-store';

        return $response;
    }

    public function confirmEmail(): Response
    {
        $user = Auth::user($this->store);
        if ($user === null) {
            return Response::redirect(Auth::loginUrl('/account/settings/email'));
        }
        $pending = $this->store->emailChange($user['id']);
        if ($pending === null) {
            return Response::redirect('/account/settings');
        }

        $fail = function (string $message): Response {
            $response = $this->emailForm([], $message);
            $response->status = 422;

            return $response;
        };

        $code = SignupCode::normalize(Request::post('code'));
        if ($code === null) {
            return $fail('Enter the ' . SignupCode::LENGTH . '-digit code from the email.');
        }
        if ($pending['expires_at'] < time()) {
            return $fail('That code has expired. Cancel and ask for a new one.');
        }
        if ($pending['attempts'] >= self::CODE_ATTEMPTS) {
            return $fail('Too many wrong codes. Cancel and ask for a new one.');
        }
        if (!SignupCode::matches($code, $pending['code_hash'])) {
            $this->store->recordWrongEmailCode($user['id']);
            AuditLog::info("Wrong email-change code: user {$user['id']}");
            $left = self::CODE_ATTEMPTS - $pending['attempts'] - 1;

            return $fail($left > 0
                ? "That code isn't right. You can try $left more " . ($left === 1 ? 'time.' : 'times.')
                : "That code isn't right, and that was the last try for it. Cancel and ask for a new one.");
        }

        $old = (string) ($this->store->findUserById($user['id'])['email'] ?? '');
        try {
            $this->store->applyEmailChange($user['id'], $pending['new_email']);
        } catch (\PDOException $e) {
            // Another account took the address while this one was waiting for its code.
            $this->store->cancelEmailChange($user['id']);
            $_SESSION[self::FLASH_KEY] = 'That email address was taken in the meantime, so it was not changed.';

            return Response::redirect('/account/settings');
        }
        AuditLog::info("Email changed: user {$user['id']}");
        $this->sendChangedNotice($old, $user['username'], $pending['new_email']);
        $_SESSION[self::FLASH_KEY] = 'Your email address is now ' . $pending['new_email'] . '.';

        return Response::redirect('/account/settings');
    }

    public function cancelEmail(): Response
    {
        $user = Auth::user($this->store);
        if ($user === null) {
            return Response::redirect(Auth::loginUrl('/account/settings'));
        }
        $this->store->cancelEmailChange($user['id']);
        $_SESSION[self::FLASH_KEY] = 'The email change was cancelled.';

        return Response::redirect('/account/settings');
    }

    // ---- Delete account ----

    /** Needs the password and the username typed out, and no subscription still running. */
    public function deleteAccount(): Response
    {
        $user = Auth::user($this->store);
        if ($user === null) {
            return Response::redirect(Auth::loginUrl('/account/settings'));
        }

        $refused = $this->checkPassword($user['id'], $this->raw('current'));
        if ($refused !== null) {
            return $this->fail($refused);
        }
        if (Request::post('confirm') !== $user['username']) {
            return $this->fail('Type your username exactly to confirm that you want to delete the account.');
        }
        if (($this->hasSubscription)($user['id'])) {
            return $this->fail('Cancel your subscription before deleting the account, so you are not charged for something you can no longer use.');
        }

        $this->deleter->delete($user['id']);
        AuditLog::info("Account deleted: '" . AuditLog::clean($user['username']) . "' (user {$user['id']})");
        Auth::signOut();
        $_SESSION['account_flash'] = 'Your account and everything in it was deleted.';

        return Response::redirect('/account/login');
    }

    // ---- Helpers ----

    /**
     * Whether $password is this account's. Null when it is; otherwise what to tell the user.
     * Wrong guesses count toward the same lockout as signing in.
     */
    private function checkPassword(int $userId, string $password): ?string
    {
        $account = $this->store->findUserById($userId);
        $hash = $account['password_hash'] ?? null;
        if ($account === null || !is_string($hash)) {
            return 'This account has no password, so this cannot be done.';
        }
        if ((int) $account['locked_until'] > time()) {
            return 'Too many wrong passwords. Try again in a few minutes.';
        }
        if (!password_verify($password, $hash)) {
            $this->store->recordFailedLogin($userId, self::MAX_FAILURES, self::LOCK_SECONDS);
            AuditLog::info("Settings change refused (wrong current password): user $userId");

            return 'Your current password is not right.';
        }

        return null;
    }

    private function sendEmailCode(string $email, string $username, string $code): bool
    {
        if (!Mailer::isConfigured()) {
            // Only outside production (changeEmail() refuses there), so this can be tried locally.
            Log::info("Email-change code for '" . AuditLog::clean($username) . "': $code (SMTP is not configured, so it is logged instead of emailed)", 'account');

            return true;
        }
        $minutes = intdiv(self::CODE_TTL, 60);
        $body = "Hi $username,\n\n"
            . "Enter this code on barrven.com to make this the email address of your account:\n\n$code\n\n"
            . "It expires in $minutes minutes. If you didn't ask for this, ignore this email and nothing changes.\n";
        try {
            Mailer::send($email, 'Your barrven.com email-change code', $body);

            return true;
        } catch (\Throwable $e) {
            Log::error('Email-change code email failed: ' . $e->getMessage(), 'account');

            return false;
        }
    }

    /** Tells the OLD address, so someone who got into the account can't quietly move it. Best effort. */
    private function sendChangedNotice(string $old, string $username, string $new): void
    {
        if ($old === '' || !Mailer::isConfigured()) {
            return;
        }
        $body = "Hi $username,\n\nThe email address of your barrven.com account was changed to $new.\n\n"
            . "If that was you, nothing more to do. If it wasn't, reset your password right away at the log-in page.\n";
        try {
            Mailer::send($old, 'Your barrven.com email address was changed', $body);
        } catch (\Throwable $e) {
            Log::error('Email-change notice failed: ' . $e->getMessage(), 'account');
        }
    }


    private function fail(string $error): Response
    {
        $response = $this->show([], $error);
        $response->status = 422;

        return $response;
    }

    /** @param array{id: int, username: string} $user */
    private function page(array $user, ?string $notice, ?string $error): Response
    {
        $account = $this->store->findUserById($user['id']) ?? [];

        return View::page('account', 'settings', [
            'username' => $user['username'],
            'email' => (string) ($account['email'] ?? ''),
            'since' => substr((string) ($account['created_at'] ?? ''), 0, 10),
            'notice' => $notice,
            'error' => $error,
            'pendingEmail' => $this->store->emailChange($user['id'])['new_email'] ?? null,
        ], [
            'title' => 'Account settings',
            'styles' => ['account/account.css'],
        ]);
    }

    /** Passwords are not trimmed. */
    private function raw(string $key): string
    {
        return is_string($_POST[$key] ?? null) ? $_POST[$key] : '';
    }
}
