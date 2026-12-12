<?php

declare(strict_types=1);

/**
 * Dependency-free test runner:  php modules/randomizer/tests/run.php
 * Checks the sheet music data: every file the page can ask for exists, is well-formed MusicXML and stays in
 * the trumpet's range (treble clef), and the generators still rebuild the originals.
 */

require dirname(__DIR__, 3) . '/src/bootstrap.php';

use Core\HttpException;
use Modules\Randomizer\StateStore;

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

$dir = dirname(__DIR__) . '/data/mxml';
$steps = ['C' => 0, 'D' => 2, 'E' => 4, 'F' => 5, 'G' => 7, 'A' => 9, 'B' => 11];

/** @return list<int>|null MIDI numbers of the pitched notes, null if the file is not well-formed */
function midis(string $path): ?array
{
    global $steps;
    $doc = new DOMDocument();
    if (!@$doc->loadXML((string) file_get_contents($path))) {
        return null;
    }
    $out = [];
    foreach ($doc->getElementsByTagName('note') as $note) {
        $step = $note->getElementsByTagName('step')->item(0);
        if ($step !== null) {
            $out[] = $steps[$step->textContent] + (int) ($note->getElementsByTagName('alter')->item(0)?->textContent ?? 0)
                + 12 * ((int) $note->getElementsByTagName('octave')->item(0)->textContent + 1);
        }
    }

    return $out;
}

echo "Bass and treble clef files\n";
$bass = array_values(array_filter(glob($dir . '/*.musicxml') ?: [], static fn (string $f): bool => !str_ends_with($f, '-treble.musicxml') && !str_contains($f, '/jazz-')));
$missing = array_filter($bass, static fn (string $f): bool => !is_file(substr($f, 0, -9) . '-treble.musicxml'));
check('there are 426 scale and arpeggio files', count($bass) === 426);
check('every one has a treble clef copy', $missing === []);

$outOfRange = [];
$broken = [];
foreach (glob($dir . '/*-treble.musicxml') ?: [] as $file) {
    $notes = midis($file);
    if ($notes === null) {
        $broken[] = basename($file);
    } elseif ($notes === [] || min($notes) < 54 || max($notes) > 84) {
        $outOfRange[] = basename($file);
    }
}
check('every treble clef file is well-formed', $broken === []);
check('every treble clef note is between written F#3 and C6', $outOfRange === []);

echo "Treble generator\n";
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/bin/make-treble.php') . ' --check', $lines, $code);
check('make-treble.php --check rebuilds every original file exactly', $code === 0);

echo "Jazz scales\n";
$jazz = json_decode((string) file_get_contents(dirname(__DIR__) . '/data/jazz.json'), true);
$types = $jazz['types'] ?? [];
check('there are 16 jazz scale types, each on 12 roots', count($types) === 16 && count(array_filter($types, static fn (array $t): bool => count($t['roots']) === 12)) === 16);

$absent = [];
$jazzBroken = [];
$jazzOut = [];
foreach ($types as $type) {
    foreach ($type['roots'] as $root) {
        foreach (['', '-treble'] as $suffix) {
            $names = ["jazz-{$type['id']}-{$root['slug']}$suffix.musicxml"];
            if ($type['chord'] !== null) {
                $names[] = "jazz-{$type['id']}-{$root['slug']}-chord$suffix.musicxml";
            }
            foreach ($names as $name) {
                if (!is_file("$dir/$name")) {
                    $absent[] = $name;
                    continue;
                }
                $notes = midis("$dir/$name");
                if ($notes === null) {
                    $jazzBroken[] = $name;
                } elseif ($suffix === '-treble' && (min($notes) < 54 || max($notes) > 84)) {
                    $jazzOut[] = $name;
                }
            }
        }
    }
}
check('every jazz file the page can ask for exists', $absent === []);
check('every jazz file is well-formed', $jazzBroken === []);
check('every jazz treble clef note is in the trumpet range', $jazzOut === []);

$dorian = midis("$dir/jazz-dorian-C.musicxml");
check('C Dorian goes up an octave and back: C D Eb F G A Bb C Bb A G F Eb D C', $dorian === [48, 50, 51, 53, 55, 57, 58, 60, 58, 57, 55, 53, 51, 50, 48]);
$locrianChord = midis("$dir/jazz-locrian-E-chord.musicxml");
check('the E Locrian chord is a half-diminished 7th arpeggio: E G Bb D E D Bb G E', $locrianChord === [40, 43, 46, 50, 52, 50, 46, 43, 40]);
check('a pentatonic scale has no chord arpeggio', !is_file("$dir/jazz-minor-pentatonic-C-chord.musicxml") && $types[14]['id'] === 'minor-pentatonic' && $types[14]['chord'] === null);

echo "Saved state for accounts\n";
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec((string) file_get_contents(dirname(__DIR__) . '/migrations/001_state.sql'));
$states = new StateStore($db);
$refuses = static function (callable $fn): bool {
    try {
        $fn();
    } catch (HttpException $e) {
        return $e->getCode() === 422;
    }

    return false;
};
check('a new account has nothing saved', $states->load(1) === []);
$states->apply(1, ['scale-randomizer-clef' => 'treble', 'scale-randomizer-tempo' => '96']);
check('saves what it is given', $states->load(1) === ['scale-randomizer-clef' => 'treble', 'scale-randomizer-tempo' => '96']);
$states->apply(1, ['scale-randomizer-tempo' => '120', 'scale-randomizer-clef' => null]);
check('updates one value and removes another', $states->load(1) === ['scale-randomizer-tempo' => '120']);
check('keeps each account separate', $states->load(2) === []);
check('refuses a name it does not know', $refuses(static fn () => $states->apply(1, ['anything' => 'x'])));
check('refuses a value that is not a string', $refuses(static fn () => $states->apply(1, ['scale-randomizer-tempo' => ['x']])));
check('refuses a value that is too large', $refuses(static fn () => $states->apply(1, ['scale-randomizer-presets' => str_repeat('x', StateStore::MAX_VALUE + 1)])));
check('refuses an empty change', $refuses(static fn () => $states->apply(1, [])));
check('a refused change saves nothing', $states->load(1) === ['scale-randomizer-tempo' => '120']);

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
