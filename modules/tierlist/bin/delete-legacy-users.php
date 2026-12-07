<?php

declare(strict_types=1);

/**
 * Delete tier-list accounts that never got a password, and their uploads.
 *
 *   php modules/tierlist/bin/delete-legacy-users.php
 *
 * Only rows with password_hash IS NULL are removed. An account that has a
 * password is left alone, including its lists and files. Lists, showdowns
 * and reset tokens are removed by the database (ON DELETE CASCADE). Uploaded
 * files under storage/uploads/tierlist/<user id>/ are removed here.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__, 3) . '/src/bootstrap.php';

use Modules\Tierlist\Store;

$store = new Store();
$users = $store->passwordlessUsers();

if ($users === []) {
    echo "No password-less accounts.\n";
    exit(0);
}

$deleted = 0;
foreach ($users as $user) {
    $id = $user['user_id'];
    $name = $user['username'];
    if (!$store->deletePasswordless($id)) {
        fwrite(STDERR, "Skipped '$name' (user $id): it has a password, or it was already removed.\n");
        continue;
    }

    $files = removeUploadDir($id);
    echo "Deleted '$name' (user $id)";
    echo $files === null ? ". Uploads were left in place.\n" : ", removed $files uploaded file(s).\n";
    $deleted++;
}

echo "Deleted $deleted password-less account(s).\n";
exit(0);

/**
 * Removes storage/uploads/tierlist/<id> after checking the path stays inside
 * that uploads directory. Returns how many files were removed, or null when
 * the directory was refused.
 */
function removeUploadDir(int $userId): ?int
{
    $parent = realpath(STORAGE_ROOT . '/uploads/tierlist');
    $dir = Store::uploadDir($userId);
    if (!is_dir($dir)) {
        return 0;
    }

    $real = realpath($dir);
    $prefix = $parent === false ? '' : $parent . DIRECTORY_SEPARATOR;
    if ($parent === false || $real === false || !str_starts_with($real, $prefix)) {
        fwrite(STDERR, "Skipped uploads for user $userId: $dir is outside storage/uploads/tierlist.\n");

        return null;
    }

    $count = 0;
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($items as $item) {
        $path = $item->getPathname();
        if ($item->isDir()) {
            rmdir($path);
        } elseif (unlink($path)) {
            $count++;
        }
    }
    rmdir($real);

    return $count;
}
