<?php

declare(strict_types=1);

/**
 * Create an admin, or reset one's password and 2FA.
 *
 *   php modules/admin/bin/create-admin.php <username> <email> [--role=owner|editor]
 *   php modules/admin/bin/create-admin.php <username> --reset
 *   php modules/admin/bin/create-admin.php <username> --set-role=owner|editor
 *
 * Prints a random password and an authenticator key ONCE. Add the key to an
 * authenticator app (manual entry, "time based") before closing the terminal.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__, 3) . '/src/bootstrap.php';

use Modules\Admin\Audit;
use Modules\Admin\Guard;
use Modules\Admin\Store;
use Modules\Admin\Totp;

$args = array_slice($argv, 1);
$flags = array_values(array_filter($args, static fn (string $a): bool => str_starts_with($a, '--')));
$positional = array_values(array_filter($args, static fn (string $a): bool => !str_starts_with($a, '--')));

$reset = in_array('--reset', $flags, true);
$role = 'owner';
$setRole = null;
foreach ($flags as $flag) {
    if (str_starts_with($flag, '--role=')) {
        $role = substr($flag, 7);
    }
    if (str_starts_with($flag, '--set-role=')) {
        $setRole = substr($flag, 11);
    }
}

$username = $positional[0] ?? '';
$email = $positional[1] ?? '';

$usage = "Usage:\n  php modules/admin/bin/create-admin.php <username> <email> [--role=owner|editor]\n"
    . "  php modules/admin/bin/create-admin.php <username> --reset\n"
    . "  php modules/admin/bin/create-admin.php <username> --set-role=owner|editor\n";

if (!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_-]{2,29}$/', $username)) {
    fwrite(STDERR, "Username must be 3-30 letters, numbers, _ or -.\n$usage");
    exit(1);
}
if (!Guard::roleAtLeast($role, 'editor')) {
    fwrite(STDERR, "Unknown role '$role'.\n$usage");
    exit(1);
}

$store = new Store();
$existing = $store->findByUsername($username);

// Change an existing admin's role. The password and 2FA key stay as they are, and Guard reads
// the role from the database on every request, so it applies from the admin's next page.
if ($setRole !== null) {
    if ($reset) {
        fwrite(STDERR, "Use --set-role and --reset separately.\n$usage");
        exit(1);
    }
    if (!Guard::roleAtLeast($setRole, 'editor')) {
        fwrite(STDERR, "Unknown role '$setRole'.\n$usage");
        exit(1);
    }
    if ($existing === null) {
        fwrite(STDERR, "No admin named '$username'.\n");
        exit(1);
    }
    $id = (int) $existing['admin_id'];
    $old = (string) $existing['role'];
    if ($old === $setRole) {
        echo "Admin '{$existing['username']}' is already $setRole.\n";
        exit(0);
    }
    $store->setRole($id, $setRole);
    Audit::record('admin.role_changed', $id, (string) $existing['username'], "$old -> $setRole, via CLI");
    echo "Admin '{$existing['username']}' is now $setRole (was $old).\n";
    exit(0);
}

if ($reset && $existing === null) {
    fwrite(STDERR, "No admin named '$username'.\n");
    exit(1);
}
if (!$reset) {
    if ($existing !== null) {
        fwrite(STDERR, "Admin '$username' already exists. Use --reset to issue a new password and 2FA key.\n");
        exit(1);
    }
    if (strlen($email) > 200 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        fwrite(STDERR, "A valid email is required.\n$usage");
        exit(1);
    }
}

// 20 characters from an alphabet without look-alikes (no 0/O, 1/l/I).
$alphabet = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
$password = '';
for ($i = 0; $i < 20; $i++) {
    $password .= $alphabet[random_int(0, strlen($alphabet) - 1)];
}
$secret = Totp::generateSecret();
$hash = password_hash($password, PASSWORD_DEFAULT);

if ($reset) {
    $id = (int) $existing['admin_id'];
    $username = (string) $existing['username'];
    $email = (string) $existing['email'];
    $store->resetCredentials($id, $hash, $secret);
    Audit::record('admin.reset', $id, $username, 'via CLI');
} else {
    $id = $store->create($username, strtolower($email), $hash, $secret, $role);
    Audit::record('admin.created', $id, $username, "role $role, via CLI");
}

$issuer = defined('APP_NAME') ? APP_NAME : 'barrven';

echo "\n";
echo $reset ? "Credentials reset for '$username'.\n" : "Admin '$username' created (role: $role).\n";
echo "\n  Username:      $username\n";
echo "  Password:      $password\n";
echo '  2FA key:       ' . implode(' ', str_split($secret, 4)) . "\n";
echo '  2FA URI:       ' . Totp::uri($secret, $email !== '' ? $email : $username, $issuer) . "\n";
echo "\nThese are shown only once. Add the 2FA key to your authenticator app\n";
echo "(manual entry, time-based) before closing this window, then sign in at /admin.\n\n";
