<?php

declare(strict_types=1);

/**
 * Dependency-free test runner:  php modules/account/tests/run.php
 * Exits non-zero if any check fails. Uses in-memory databases, never storage/db,
 * and sends no email.
 */

require dirname(__DIR__, 3) . '/src/bootstrap.php';

use Core\Response;
use Modules\Account\Auth;
use Modules\Account\AuthController;
use Modules\Account\AccountDeleter;
use Modules\Account\SettingsController;
use Modules\Account\SignupCode;
use Modules\Account\Store;

$passed = 0;
$failed = 0;

function check(string $name, bool $ok): void
{
    global $passed, $failed;
    if ($ok) {
        $passed++;
        echo "  ok   $name\n";
    } else {
        $failed++;
        echo "  FAIL $name\n";
    }
}

function memoryDb(string ...$migrations): PDO
{
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    foreach ($migrations as $file) {
        $pdo->exec((string) file_get_contents($file));
    }

    return $pdo;
}

function accountDb(): PDO
{
    $files = glob(dirname(__DIR__) . '/migrations/*.sql') ?: [];
    sort($files, SORT_NATURAL);

    return memoryDb(...$files);
}

function location(Response $response): string
{
    return (string) ($response->headers['Location'] ?? '');
}

echo "Auth::safeNext (no open redirects)\n";
check('keeps a site path', Auth::safeNext('/tierlist') === '/tierlist');
check('keeps a path with a query', Auth::safeNext('/quiz?course=a&detail=b%20c') === '/quiz?course=a&detail=b%20c');
check('refuses //host', Auth::safeNext('//evil.com') === '/');
check('refuses /\\host', Auth::safeNext('/\\evil.com') === '/');
check('refuses a full URL', Auth::safeNext('https://evil.com/') === '/');
check('refuses a relative path', Auth::safeNext('tierlist') === '/');
check('refuses control characters and spaces', Auth::safeNext("/a\r\nLocation: x") === '/' && Auth::safeNext('/a b') === '/');
check('refuses non-strings and very long paths', Auth::safeNext(['/x']) === '/' && Auth::safeNext('/' . str_repeat('a', 400)) === '/');
check('uses the given default', Auth::safeNext(null, '/quiz') === '/quiz');
check('login URL carries next', Auth::loginUrl('/quiz') === '/account/login?next=%2Fquiz');
check('register URL carries next', Auth::registerUrl('/tierlist/lists/3') === '/account/register?next=%2Ftierlist%2Flists%2F3');
check('no next for the homepage or a bad path', Auth::loginUrl('/') === '/account/login' && Auth::loginUrl('//x') === '/account/login');

echo "Auth::user and sessions\n";
$sessionStore = new Store(accountDb());
$sessionUserId = $sessionStore->createUser('sam', 'sam@example.com', 'hash');
$_SESSION = [];
check('signed out', Auth::user($sessionStore) === null);
$_SESSION[Auth::SESSION_KEY] = ['id' => '3', 'username' => 'sam'];
check('a string id is not trusted', Auth::user($sessionStore) === null);
$_SESSION[Auth::SESSION_KEY] = 'sam';
check('garbage is ignored', Auth::user($sessionStore) === null);
$_SESSION[Auth::SESSION_KEY] = ['id' => $sessionUserId, 'username' => 'sam'];
check('an old-format session (no version) is not honoured', Auth::user($sessionStore) === null && !isset($_SESSION[Auth::SESSION_KEY]));
Auth::signIn($sessionUserId, 0, time());
check('signIn stores a session the account accepts', Auth::user($sessionStore) === ['id' => $sessionUserId, 'username' => 'sam']);
Auth::signOut();
check('signOut clears it', Auth::user($sessionStore) === null);

$account = $sessionStore->findUserById($sessionUserId);
$now = 1_000_000;
$session = ['id' => $sessionUserId, 'v' => (int) $account['session_version'], 'login_at' => $now, 'seen' => $now];
check('a fresh session is valid', Auth::valid($session, $account, $now + 10));
check('no session is invalid', !Auth::valid(null, $account, $now));
check('a deleted account is invalid', !Auth::valid($session, null, $now));
check('a session for another account is invalid', !Auth::valid(['id' => $sessionUserId + 1] + $session, $account, $now));
check('idle too long is invalid', !Auth::valid($session, $account, $now + Auth::IDLE_SECONDS + 1));
check('just inside the idle limit is valid', Auth::valid($session, $account, $now + Auth::IDLE_SECONDS));
$busy = ['seen' => $now + Auth::MAX_SECONDS] + $session;
check('past the absolute limit is invalid even if active', !Auth::valid($busy, $account, $now + Auth::MAX_SECONDS + 1));
check('string ids are rejected', !Auth::valid(['id' => (string) $sessionUserId] + $session, $account, $now));
Auth::signIn($sessionUserId, 0, time());
$sessionStore->setPassword($sessionUserId, 'newhash');
check('a password reset bumps session_version', (int) $sessionStore->findUserById($sessionUserId)['session_version'] === (int) $account['session_version'] + 1);
check('a session from before the reset is no longer honoured', Auth::user($sessionStore) === null);
Auth::signOut();

echo "SignupCode\n";
$codes = array_map(static fn (): string => SignupCode::generate(), range(1, 50));
check('codes are 6 digits', array_filter($codes, static fn (string $c): bool => !preg_match('/^\d{6}$/', $c)) === []);
check('codes vary', count(array_unique($codes)) > 40);
check('pasted code with spaces works', SignupCode::normalize(" 123 456\n") === '123456');
check('dashes work', SignupCode::normalize('123-456') === '123456');
check('too short or too long is refused', SignupCode::normalize('12345') === null && SignupCode::normalize('1234567') === null);
check('empty is refused', SignupCode::normalize('') === null);
check('matches its hash', SignupCode::matches('012345', SignupCode::hash('012345')));
check('another code does not match', !SignupCode::matches('012346', SignupCode::hash('012345')));

echo "Store: one-time import of the tier list's accounts\n";
$tierlistMigrations = glob(dirname(__DIR__, 2) . '/tierlist/migrations/*.sql');
sort($tierlistMigrations, SORT_NATURAL);
$tier = memoryDb(...$tierlistMigrations);
$tier->exec("INSERT INTO users (user_id, username, home_directory, email, password_hash, failed_logins, locked_until)
             VALUES (3, 'Sam', '', 'Sam@Example.com', 'hash-sam', 2, 0),
                    (8, 'oldtimer', 'x', NULL, NULL, 0, 0),
                    (12, 'kim', '', 'kim@example.com', 'hash-kim', 0, 0)");
$db = accountDb();
$store = new Store($db);
check('nothing imported yet', !$store->imported(Store::LEGACY_IMPORT));
check('imports every account', $store->importLegacyUsers($tier) === 3);
check('marks the import done', $store->imported(Store::LEGACY_IMPORT));
check('keeps the user id', (int) ($store->findUserByName('sam')['user_id'] ?? 0) === 3);
check('keeps the password hash and counters', ($store->findUserByName('sam')['password_hash'] ?? '') === 'hash-sam'
    && (int) $store->findUserByName('sam')['failed_logins'] === 2);
check('lower-cases the email', $store->findUserByEmail('sam@example.com') !== null);
$old = $store->findUserByName('oldtimer');
check('keeps legacy username-only accounts (inert)', $old !== null && $old['password_hash'] === null && $old['email'] === null);
check('imported emails are not marked verified', $store->findUserByName('kim')['email_verified_at'] === null);
check('a second import does nothing', $store->importLegacyUsers($tier) === 0 && (int) $db->query('SELECT COUNT(*) FROM users')->fetchColumn() === 3);
check('new accounts get ids past the imported ones', $store->createUser('newbie', 'new@example.com', 'h') === 13);
$tier2 = memoryDb(...$tierlistMigrations);
$tier2->exec("INSERT INTO users (user_id, username, home_directory) VALUES (20, 'ghost', '')");
$store2 = new Store(accountDb());
$store2->importLegacyUsers($tier2);
check('a password-less account with the highest id still keeps its id and name taken', $store2->findUserByName('ghost') !== null
    && $store2->createUser('fresh', 'fresh@example.com', 'h') === 21);
check('an imported password-less account has no email or password to log in with', $store2->findUserByName('ghost')['password_hash'] === null);
$empty = new Store(accountDb());
check('no tier list database: nothing to copy, still marked done', $empty->importLegacyUsers(null) === 0 && $empty->imported(Store::LEGACY_IMPORT));

echo "Store: email aliases\n";
check('+tag is dropped', Store::emailKey('Me+shop@Example.com') === 'me@example.com');
check('gmail dots and googlemail are folded', Store::emailKey('m.e+x@googlemail.com') === 'me@gmail.com');
check('dots count on other domains', Store::emailKey('m.e@example.com') === 'm.e@example.com');
$aliasStore = new Store(accountDb());
$aliasStore->createUser('alias1', 'jo.hn@gmail.com', 'h');
check('a +tag alias is taken', $aliasStore->emailTaken('john+2@gmail.com'));
check('a dotted alias is taken', $aliasStore->emailTaken('j.o.h.n@googlemail.com'));
check('a different address is free', !$aliasStore->emailTaken('jane@gmail.com'));
try {
    $aliasStore->createUser('alias2', 'john+x@gmail.com', 'h');
    check('an alias cannot create a second account', false);
} catch (PDOException) {
    check('an alias cannot create a second account', true);
}
$legacyDb = accountDb();
$legacyDb->exec("INSERT INTO users (username, email, password_hash) VALUES ('a', 'x@example.com', 'h'), ('b', 'x+1@example.com', 'h')");
$legacyStore = new Store($legacyDb);
check('existing accounts get keys; a colliding later one is left without', (int) $legacyDb->query('SELECT COUNT(*) FROM users WHERE email_key IS NOT NULL')->fetchColumn() === 1);

echo "Store: usernames are unique in any case\n";
$caseDb = accountDb();
$caseStore = new Store($caseDb);
$caseStore->createUser('Sam', 'sam1@example.com', 'h');
try {
    $caseStore->createUser('sAM', 'sam2@example.com', 'h'); // what a racing second sign-up would reach
    check('another casing of a taken name is refused by the database', false);
} catch (PDOException) {
    check('another casing of a taken name is refused by the database', true);
}
$oldCaseDb = accountDb();
$oldCaseDb->exec("INSERT INTO users (username, email, password_hash) VALUES ('Lee', 'l1@example.com', 'h'), ('lee', 'l2@example.com', 'h'), ('Max', 'm@example.com', 'h')");
new Store($oldCaseDb);
check('existing accounts get keys; a later one differing only in case is left without',
    $oldCaseDb->query('SELECT GROUP_CONCAT(username_key) FROM (SELECT username_key FROM users ORDER BY user_id)')->fetchColumn() === 'lee,max');

echo "Store: users\n";
check('name lookup is case-insensitive', (int) ($store->findUserByName('SAM')['user_id'] ?? 0) === 3);
check('new accounts are verified', $store->findUserByName('newbie')['email_verified_at'] !== null);
try {
    $store->createUser('NewUser2', 'NEW@example.com', 'h');
    check('duplicate email is refused', false);
} catch (PDOException) {
    check('duplicate email is refused', true);
}
check('there is no way to claim a legacy username-only account', !method_exists($store, 'claimUser'));
for ($i = 0; $i < 4; $i++) {
    $store->recordFailedLogin(12, 5, 900);
}
check('four failures do not lock', (int) $store->findUserByName('kim')['locked_until'] === 0);
$store->recordFailedLogin(12, 5, 900);
check('the fifth locks the account', (int) $store->findUserByName('kim')['locked_until'] > time());
$store->createReset(12, str_repeat('a', 64), 3600);
check('reset token resolves', $store->userIdForReset(str_repeat('a', 64)) === 12);
$store->setPassword(12, 'new-hash');
$kim = $store->findUserByName('kim');
check('a reset clears the lockout and the token', (int) $kim['locked_until'] === 0 && $store->userIdForReset(str_repeat('a', 64)) === null);
check('a reset marks the email verified', $kim['email_verified_at'] !== null);

echo "Store: pending sign-ups\n";
$a = $store->createSignup('alex', 'Alex@example.com', 'h1', SignupCode::hash('111111'), 900);
check('lastCodeSentTo knows a pending address', ($store->lastCodeSentTo('alex@example.com') ?? 0) >= time() - 1);
check('no code sent to an unknown address', $store->lastCodeSentTo('nobody@example.com') === null);
$b = $store->createSignup('alex2', 'alex@example.com', 'h2', SignupCode::hash('222222'), 900);
check('a newer sign-up for the same email replaces the older', $store->signup($a) === null && $store->signup($b) !== null);
$store->recordWrongCode($b);
check('wrong codes are counted', (int) $store->signup($b)['attempts'] === 1);
$store->replaceCode($b, SignupCode::hash('333333'), 900);
$row = $store->signup($b);
check('a new code resets the count and counts the send', (int) $row['attempts'] === 0 && (int) $row['sends'] === 2
    && SignupCode::matches('333333', (string) $row['code_hash']));
$db->exec("UPDATE signups SET expires_at = 1 WHERE signup_id = $b");
$store->deleteExpiredSignups();
check('expired sign-ups are cleared', $store->signup($b) === null);

echo "Sign-up code step (AuthController::verify / resendCode)\n";
$_SERVER['REQUEST_METHOD'] = 'POST';
$controller = new AuthController($store);
$startSignup = static function (string $username, string $email, string $code = '424242') use ($store): int {
    $id = $store->createSignup($username, $email, password_hash('password1', PASSWORD_DEFAULT), SignupCode::hash($code), 900);
    $_SESSION = ['account_signup' => ['id' => $id, 'next' => '/quiz']];

    return $id;
};

$id = $startSignup('casey', 'casey@example.com');
$_POST = ['code' => '000000'];
$response = $controller->verify();
check('a wrong code is refused', $response->status === 422 && Auth::user($store) === null);
check('it counts as an attempt', (int) $store->signup($id)['attempts'] === 1);
$_POST = ['code' => '12'];
check('a malformed code is refused without counting', $controller->verify()->status === 422 && (int) $store->signup($id)['attempts'] === 1);
$_POST = ['code' => '424 242'];
$response = $controller->verify();
check('the right code redirects to next', $response->status === 302 && location($response) === '/quiz');
$casey = $store->findUserByName('casey');
check('the account is created, verified', $casey !== null && $casey['email_verified_at'] !== null && password_verify('password1', (string) $casey['password_hash']));
check('and signed in', Auth::user($store) === ['id' => (int) $casey['user_id'], 'username' => 'casey']);
check('the sign-up is gone', $store->signup($id) === null && !isset($_SESSION['account_signup']));
$_POST = ['code' => '424242'];
check('the code cannot be used again', $controller->verify()->status === 422 && $store->findUserByName('casey') !== null);

$id = $startSignup('dana', 'dana@example.com');
$_POST = ['code' => '999999'];
for ($i = 0; $i < AuthController::CODE_ATTEMPTS; $i++) {
    $controller->verify();
}
$_POST = ['code' => '424242'];
check('after five wrong codes even the right one is refused', $controller->verify()->status === 422 && $store->findUserByName('dana') === null);

$id = $startSignup('erin', 'erin@example.com');
$db->exec("UPDATE signups SET expires_at = " . (time() - 1) . " WHERE signup_id = $id");
check('an expired code is refused', $controller->verify()->status === 422 && $store->findUserByName('erin') === null);

$id = $startSignup('dupe', 'kim@example.com');
$response = $controller->verify();
check('an email taken meanwhile sends them back to step 1', $response->status === 422 && $store->signup($id) === null
    && $store->findUserByName('dupe') === null && Auth::user($store) === null);

$_SESSION = [];
check('no sign-up in this session: back to step 1', $controller->verify()->status === 422);

$id = $startSignup('fran', 'fran@example.com');
check('a resend within a minute is refused', $controller->resendCode()->status === 422 && (int) $store->signup($id)['sends'] === 1);
$db->exec("UPDATE signups SET sends = " . AuthController::CODE_SENDS . ", sent_at = 1 WHERE signup_id = $id");
check('no more resends after the limit', $controller->resendCode()->status === 422 && (int) $store->signup($id)['sends'] === AuthController::CODE_SENDS);

echo "Admin portal helpers (user list, unlock, sign out everywhere)\n";
$adminStore = new Store(accountDb());
$ann = $adminStore->createUser('Ann_100%', 'ann@example.com', 'hash');
$bob = $adminStore->createUser('bob', 'bob@example.com', 'hash');
check('list is newest first and omits password hashes', ($adminStore->listUsers()[0]['username'] ?? '') === 'bob' && !array_key_exists('password_hash', $adminStore->listUsers()[0]));
check('search matches username or email, case-insensitively', count($adminStore->listUsers('BOB')) === 1 && count($adminStore->listUsers('ann@exam')) === 1);
check('search treats % and _ literally', count($adminStore->listUsers('%')) === 1 && count($adminStore->listUsers('n_1')) === 1 && count($adminStore->listUsers('n.1')) === 0);
check('count', $adminStore->countUsers() === 2);
$adminStore->recordFailedLogin($bob, 1, 900);
check('a locked account is flagged', (int) $adminStore->findUserById($bob)['locked_until'] > time());
$adminStore->unlockUser($bob);
check('unlock clears the lock and failure count', (int) $adminStore->findUserById($bob)['locked_until'] === 0 && (int) $adminStore->findUserById($bob)['failed_logins'] === 0);
$v = (int) $adminStore->findUserById($ann)['session_version'];
$adminStore->signOutEverywhere($ann);
check('sign out everywhere bumps only that account\'s session_version', (int) $adminStore->findUserById($ann)['session_version'] === $v + 1
    && (int) $adminStore->findUserById($bob)['session_version'] === 0);

echo "Settings page\n";
$setStore = new Store(accountDb());
$setId = $setStore->createUser('pat', 'pat@example.com', password_hash('old-password', PASSWORD_DEFAULT));
$otherId = $setStore->createUser('lee', 'lee@example.com', password_hash('lee-password', PASSWORD_DEFAULT));
$settings = new SettingsController($setStore);
$_SESSION = [];
$_POST = [];
check('signed out is sent to log in and back', str_starts_with(location($settings->show()), '/account/login?next=%2Faccount%2Fsettings'));
check('signed out cannot change a password', str_starts_with(location($settings->changePassword()), '/account/login'));
Auth::signIn($setId, 0, time());
$page = $settings->show();
check('signed in sees the page, not cached', $page->status === 200 && ($page->headers['Cache-Control'] ?? '') === 'no-store');
// Rendering the layout asks the real database about the session, which unsets this test account's: sign in again.
Auth::signIn($setId, 0, time());
$_POST = ['current' => 'wrong', 'password' => 'brand-new-pw', 'password2' => 'brand-new-pw'];
check('wrong current password is refused', $settings->changePassword()->status === 422
    && password_verify('old-password', (string) $setStore->findUserById($setId)['password_hash']));
check('a wrong current password counts as a failed attempt', (int) $setStore->findUserById($setId)['failed_logins'] === 1);
Auth::signIn($setId, 0, time());
$_POST = ['current' => 'old-password', 'password' => 'short', 'password2' => 'short'];
check('too short is refused', $settings->changePassword()->status === 422);
Auth::signIn($setId, 0, time());
$_POST = ['current' => 'old-password', 'password' => 'brand-new-pw', 'password2' => 'different-pw'];
check('mismatch is refused', $settings->changePassword()->status === 422);
Auth::signIn($setId, 0, time());
$_POST = ['current' => 'old-password', 'password' => 'old-password', 'password2' => 'old-password'];
check('the same password is refused', $settings->changePassword()->status === 422);
Auth::signIn($setId, 0, time());
$_POST = ['current' => 'old-password', 'password' => 'brand-new-pw', 'password2' => 'brand-new-pw'];
$before = (int) $setStore->findUserById($setId)['session_version'];
$done = $settings->changePassword();
check('a valid change redirects back to settings', location($done) === '/account/settings');
check('the new password works and the old one does not', password_verify('brand-new-pw', (string) $setStore->findUserById($setId)['password_hash'])
    && !password_verify('old-password', (string) $setStore->findUserById($setId)['password_hash']));
check('other browsers are signed out (version bumped)', (int) $setStore->findUserById($setId)['session_version'] === $before + 1);
check('this browser stays signed in', Auth::user($setStore) === ['id' => $setId, 'username' => 'pat']);
check('another account is untouched', password_verify('lee-password', (string) $setStore->findUserById($otherId)['password_hash'])
    && (int) $setStore->findUserById($otherId)['session_version'] === 0);
$_POST = [];
$out = $settings->signOutEverywhere();
check('sign out everywhere ends this session and goes to log in', location($out) === '/account/login' && Auth::user($setStore) === null);

echo "Change email\n";
$mailStore = new Store(accountDb());
$mailId = $mailStore->createUser('kim', 'kim@example.com', password_hash('kim-password', PASSWORD_DEFAULT));
$mailStore->createUser('taken', 'taken@example.com', 'h');
$mailer = new SettingsController($mailStore);
$signIn = static fn () => Auth::signIn($mailId, (int) $mailStore->findUserById($mailId)['session_version'], time());
$_SESSION = [];
$signIn();
$_POST = ['email' => 'new@example.com', 'current' => 'nope'];
check('a wrong password is refused', $mailer->changeEmail()->status === 422 && $mailStore->emailChange($mailId) === null);
$signIn();
$_POST = ['email' => 'not-an-email', 'current' => 'kim-password'];
check('an invalid address is refused', $mailer->changeEmail()->status === 422);
$signIn();
$_POST = ['email' => 'KIM@example.com', 'current' => 'kim-password'];
check('your current address is refused', $mailer->changeEmail()->status === 422);
$signIn();
$_POST = ['email' => 'taken+tag@example.com', 'current' => 'kim-password'];
check('an address another account uses is refused', $mailer->changeEmail()->status === 422);
$signIn();
$_POST = ['email' => 'new@example.com', 'current' => 'kim-password'];
$started = $mailer->changeEmail();
check('a valid request goes to the code page', location($started) === '/account/settings/email');
check('the address is not changed yet', $mailStore->findUserById($mailId)['email'] === 'kim@example.com'
    && ($mailStore->emailChange($mailId)['new_email'] ?? '') === 'new@example.com');
$signIn();
check('asking again straight away is refused (cooldown)', $mailer->changeEmail()->status === 422);
$signIn();
$mailStore->startEmailChange($mailId, 'new@example.com', SignupCode::hash('123456'), SettingsController::CODE_TTL);
$_POST = ['code' => '000000'];
check('a wrong code is refused and counted', $mailer->confirmEmail()->status === 422 && $mailStore->emailChange($mailId)['attempts'] === 1
    && $mailStore->findUserById($mailId)['email'] === 'kim@example.com');
$signIn();
$_POST = ['code' => 'abc'];
check('a non-code is refused', $mailer->confirmEmail()->status === 422);
$signIn();
for ($i = 0; $i < SettingsController::CODE_ATTEMPTS; $i++) {
    $_POST = ['code' => '000000'];
    $mailer->confirmEmail();
    $signIn();
}
$_POST = ['code' => '123456'];
check('after too many wrong codes even the right one is refused', $mailer->confirmEmail()->status === 422
    && $mailStore->findUserById($mailId)['email'] === 'kim@example.com');
$signIn();
$mailStore->startEmailChange($mailId, 'new@example.com', SignupCode::hash('123456'), -5);
check('an expired code is refused', $mailer->confirmEmail()->status === 422);
$signIn();
$mailStore->startEmailChange($mailId, 'new@example.com', SignupCode::hash('123456'), SettingsController::CODE_TTL);
$_POST = ['code' => '123 456'];
$changed = $mailer->confirmEmail();
check('the right code changes the address and ends the change', location($changed) === '/account/settings'
    && $mailStore->findUserById($mailId)['email'] === 'new@example.com' && $mailStore->emailChange($mailId) === null);
check('the new address is now taken, and so are its aliases', $mailStore->emailTaken('new@example.com'));
check('the old address is free again', !$mailStore->emailTaken('kim@example.com'));
$signIn();
$mailStore->startEmailChange($mailId, 'again@example.com', SignupCode::hash('111111'), SettingsController::CODE_TTL);
$cancelled = $mailer->cancelEmail();
check('cancel drops the pending change', location($cancelled) === '/account/settings' && $mailStore->emailChange($mailId) === null);
$signIn();
$mailStore->startEmailChange($mailId, 'taken@example.com', SignupCode::hash('222222'), SettingsController::CODE_TTL);
$_POST = ['code' => '222222'];
check('an address taken meanwhile is not applied', location($mailer->confirmEmail()) === '/account/settings'
    && $mailStore->findUserById($mailId)['email'] === 'new@example.com' && $mailStore->emailChange($mailId) === null);
$_SESSION = [];
check('signed out cannot reach the code page', str_starts_with(location($mailer->emailForm()), '/account/login'));

echo "Delete account\n";
$delStore = new Store(accountDb());
$delId = $delStore->createUser('del', 'del@example.com', password_hash('del-password', PASSWORD_DEFAULT));
$keepId = $delStore->createUser('keep', 'keep@example.com', password_hash('keep-password', PASSWORD_DEFAULT));
$erased = [];
$deleter = new AccountDeleter($delStore, [static function (int $id) use (&$erased): void { $erased[] = "a$id"; }, static function (int $id) use (&$erased): void { $erased[] = "b$id"; }]);
$subscribed = false;
$del = new SettingsController($delStore, $deleter, static function (int $id) use (&$subscribed): bool { return $subscribed; });
$delIn = static fn () => Auth::signIn($delId, (int) $delStore->findUserById($delId)['session_version'], time());
$_SESSION = [];
$delIn();
$_POST = ['current' => 'wrong', 'confirm' => 'del'];
check('a wrong password does not delete', $del->deleteAccount()->status === 422 && $delStore->findUserById($delId) !== null && $erased === []);
$delIn();
$_POST = ['current' => 'del-password', 'confirm' => 'Del'];
check('the username must be typed exactly', $del->deleteAccount()->status === 422 && $delStore->findUserById($delId) !== null);
$delIn();
$subscribed = true;
$_POST = ['current' => 'del-password', 'confirm' => 'del'];
check('an active subscription blocks it', $del->deleteAccount()->status === 422 && $delStore->findUserById($delId) !== null && $erased === []);
$delIn();
$subscribed = false;
$delStore->startEmailChange($delId, 'later@example.com', SignupCode::hash('333333'), 900);
$out = $del->deleteAccount();
check('with everything right the account is deleted', location($out) === '/account/login' && $delStore->findUserById($delId) === null);
check('every module eraser ran for that account only', $erased === ['a' . $delId, 'b' . $delId]);
check('the session is gone', Auth::user($delStore) === null);
check('its pending email change went with it', $delStore->emailChange($delId) === null);
check('another account is untouched', $delStore->findUserById($keepId) !== null);
$failing = new AccountDeleter($delStore, [static function (int $id): void { throw new RuntimeException('disk full'); }]);
$threw = false;
try {
    $failing->delete($keepId);
} catch (RuntimeException $e) {
    $threw = true;
}
check('if a module fails the account stays so it can be retried', $threw && $delStore->findUserById($keepId) !== null);

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
