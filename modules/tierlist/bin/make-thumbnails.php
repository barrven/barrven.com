<?php

declare(strict_types=1);

/**
 * Make the thumbnail of every tier list file that has none (uploads from before thumbnails existed).
 *
 *   sudo -u www-data php modules/tierlist/bin/make-thumbnails.php
 *
 * Safe to run again: files that already have a thumbnail are skipped. Run it as the web user so the new
 * files belong to it. Needs the PHP gd extension for images and ffmpeg for videos; without one of them
 * those files are counted as "no thumbnail" and the pages keep using the originals. The pages also make a
 * missing thumbnail the first time it is asked for, so this only saves that wait.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__, 3) . '/src/bootstrap.php';

use Modules\Tierlist\Store;
use Modules\Tierlist\Thumbnail;

echo 'Images: ' . (Thumbnail::canMakeImages() ? 'GD available' : 'NO GD (images will be skipped)') . "\n";
echo 'Videos: ' . (Thumbnail::ffmpeg() !== null ? 'ffmpeg available' : 'NO ffmpeg (videos will be skipped)') . "\n";

$files = (new Store())->allFiles();
$made = $had = $none = $missing = 0;

foreach ($files as $i => ['user_id' => $userId, 'file_name' => $name]) {
    if (!is_file(Store::uploadDir($userId) . '/' . basename($name))) {
        $missing++;                       // a row whose file is gone from disk
        continue;
    }
    if (Thumbnail::find($userId, $name) !== null) {
        $had++;
        continue;
    }
    if (Thumbnail::make($userId, $name) !== null) {
        $made++;
    } else {
        $none++;
        fwrite(STDERR, "No thumbnail could be made for user $userId, $name\n");
    }
    if (($made + $none) % 50 === 0) {
        echo '  ' . ($i + 1) . ' of ' . count($files) . " checked...\n";
    }
}

printf("Done: %d files. %d new thumbnails, %d already had one, %d could not be made, %d files missing from disk.\n",
    count($files), $made, $had, $none, $missing);
exit($none === 0 ? 0 : 1);
