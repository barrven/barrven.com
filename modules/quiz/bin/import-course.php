<?php

declare(strict_types=1);

/**
 * Load built-in courses from seed files into storage/db/quiz.sqlite.
 *
 *   php modules/quiz/bin/import-course.php modules/quiz/data/seed/*.json
 *
 * Safe to run again (run it after every deploy): a course is matched by its
 * slug and its sections and lessons are replaced; an unchanged file writes
 * nothing. Exits non-zero if any file could not be imported.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__, 3) . '/src/bootstrap.php';

use Core\Db;
use Modules\Quiz\CourseImport;

$files = array_slice($argv, 1);
if ($files === []) {
    fwrite(STDERR, "Usage:\n  php modules/quiz/bin/import-course.php <seed.json> [<seed.json> ...]\n");
    exit(1);
}

$importer = new CourseImport(Db::module('quiz'));
$failed = 0;

foreach ($files as $file) {
    $name = basename($file);
    if (!is_file($file) || !is_readable($file)) {
        fwrite(STDERR, "$name: file not found or not readable.\n");
        $failed++;
        continue;
    }

    try {
        $data = json_decode((string) file_get_contents($file), true, 64, JSON_THROW_ON_ERROR);
        $done = $importer->import($data);
    } catch (\JsonException $e) {
        fwrite(STDERR, "$name: not valid JSON ({$e->getMessage()}).\n");
        $failed++;
        continue;
    } catch (\InvalidArgumentException $e) {
        fwrite(STDERR, "$name: not imported.\n  " . str_replace("\n", "\n  ", $e->getMessage()) . "\n");
        $failed++;
        continue;
    }

    echo "$name: {$done['slug']} {$done['result']} ({$done['sections']} sections, {$done['lessons']} lessons)\n";
}

exit($failed === 0 ? 0 : 1);
