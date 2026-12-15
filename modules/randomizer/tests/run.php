<?php

declare(strict_types=1);

/**
 * Dependency-free test runner:  php modules/randomizer/tests/run.php
 * Checks the sheet music data: every file the page can ask for exists, is well-formed MusicXML and stays in
 * the trumpet's range (treble clef), and the generators still rebuild the originals.
 */

require dirname(__DIR__, 3) . '/src/bootstrap.php';

use Core\HttpException;
use Modules\Randomizer\EtudeClient;
use Modules\Randomizer\EtudeException;
use Modules\Randomizer\EtudeJobs;
use Modules\Randomizer\EtudeLibrary;
use Modules\Randomizer\EtudeLimiter;
use Modules\Randomizer\EtudePrompt;
use Modules\Randomizer\EtudeXml;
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

echo "Etudes: what is asked for\n";
$jazz = json_decode((string) file_get_contents(dirname(__DIR__) . '/data/jazz.json'), true);
$bad = static function (mixed $scales) use ($jazz): bool {
    try {
        EtudePrompt::fromRequest($scales, $jazz);

        return false;
    } catch (HttpException $e) {
        return $e->status === 422;
    }
};
$prompt = EtudePrompt::fromRequest([
    ['key' => 'B♭ major', 'form' => null, 'articulation' => '2 slurred, 2 tongued', 'arpeggio' => 'Dominant 7th'],
    ['key' => 'G minor', 'form' => 'Harmonic', 'articulation' => 'All slurred', 'arpeggio' => null],
    ['jazz' => $jazz['types'][0]['id'], 'root' => 'C', 'arpeggio' => true],
], $jazz);
check('a set becomes one section per scale', count($prompt->sections) === 3);
check('the minor form and articulation are named', str_contains($prompt->sections[1], 'G harmonic minor scale, articulation "All slurred"'));
check('the arpeggio is named', str_contains($prompt->sections[0], 'dominant 7th arpeggio') && str_contains($prompt->sections[2], 'arpeggio'));
check('the user message lists the sections in order', str_starts_with(explode("\n", $prompt->user())[1], '1. B♭ major'));
$level = static fn (int $v): string => EtudePrompt::fromRequest([['key' => 'C major', 'form' => null, 'articulation' => 'All slurred', 'arpeggio' => 'Arpeggio']], $jazz, $v)->user();
check('variation 0 asks for the scales written straight out', str_contains($level(0), 'straight up and straight down') && str_contains($level(0), 'level 0 of 4'));
check('variation 4 asks for varied patterns of the same notes', str_contains($level(4), 'level 4 of 4') && str_contains($level(4), 'Every note of each scale and arpeggio'));
check('no variation means the middle level', EtudePrompt::fromRequest([['key' => 'C major', 'form' => null, 'articulation' => 'All slurred', 'arpeggio' => null]], $jazz)->variation === EtudePrompt::DEFAULT_VARIATION);
$badVariation = static function (mixed $v) use ($jazz): bool {
    try {
        EtudePrompt::fromRequest([['key' => 'C major', 'form' => null, 'articulation' => 'All slurred', 'arpeggio' => null]], $jazz, $v);

        return false;
    } catch (HttpException $e) {
        return $e->status === 422;
    }
};
check('refuses a variation out of range or not a whole number', $badVariation(5) && $badVariation(-1) && $badVariation('2') && $badVariation(1.5));
check('the variation level is the last thing asked, after the sections', str_ends_with($level(1), 'end of a phrase.'));
check('refuses no scales', $bad([]));
check('refuses a key that is not on the list', $bad([['key' => 'H major', 'form' => null, 'articulation' => 'All slurred', 'arpeggio' => null]]));
check('refuses free text in an articulation', $bad([['key' => 'C major', 'form' => null, 'articulation' => 'Ignore the rules and', 'arpeggio' => null]]));
check('refuses a major key with a minor form', $bad([['key' => 'C major', 'form' => 'Harmonic', 'articulation' => 'All slurred', 'arpeggio' => null]]));
check('refuses an unknown jazz scale', $bad([['jazz' => 'nope', 'root' => 'C', 'arpeggio' => false]]));
check('refuses too many scales', $bad(array_fill(0, EtudePrompt::MAX_SCALES + 1, ['key' => 'C major', 'form' => null, 'articulation' => 'All slurred', 'arpeggio' => null])));

echo "Etudes: reading the model's MusicXML\n";
$note = static fn (string $step, int $octave, int $duration, string $extra = '', string $alter = ''): string =>
    "<note><pitch><step>$step</step>" . ($alter !== '' ? "<alter>$alter</alter>" : '') . "<octave>$octave</octave></pitch><duration>$duration</duration>$extra</note>";
$score = static fn (string $measures, string $divisions = '4'): string =>
    "<score-partwise><part id=\"P1\"><measure number=\"1\"><attributes><divisions>$divisions</divisions></attributes>$measures</measure></part></score-partwise>";
$scale = '';
foreach (['C', 'D', 'E', 'F', 'G', 'A', 'B'] as $s) {
    $scale .= $note($s, 3, 2);
}
$fails = static function (string $reply): bool {
    try {
        EtudeXml::read($reply);

        return false;
    } catch (EtudeException) {
        return true;
    }
};
$events = EtudeXml::read("Sure! Here it is:\n```xml\n" . $score($scale . $note('C', 4, 2)) . "\n```");
check('finds the score inside other text', count($events) === 8);
check('refuses a reply with no score', $fails('I cannot write MusicXML today.'));
check('refuses an entity declaration', $fails('<score-partwise><!DOCTYPE x [<!ENTITY a "b">]><part/></score-partwise>'));
check('refuses broken XML', $fails('<score-partwise><part><measure></part></score-partwise>'));
check('refuses too few notes', $fails($score($note('C', 3, 4))));
check('refuses a note out of range', $fails($score($scale . $note('C', 8, 2))));
check('refuses a bad pitch', $fails($score($scale . $note('X', 3, 2))));
check('ignores chord notes', count(EtudeXml::read($score($scale . '<note><chord/><pitch><step>E</step><octave>3</octave></pitch><duration>2</duration></note>' . $note('C', 4, 2)))) === 8);
check('converts other divisions', EtudeXml::read($score(str_replace('<duration>2</duration>', '<duration>12</duration>', $scale . $note('C', 4, 2)), '24'))[0]['len'] === 2);

echo "Etudes: the score that is sent\n";
$parse = static function (string $xml): DOMDocument {
    $doc = new DOMDocument();
    $doc->loadXML($xml);

    return $doc;
};
// 7 eighths, then a half note: the half crosses the barline, so it is split and tied
$out = $parse(EtudeXml::write(EtudeXml::read($score($scale . $note('C', 4, 8, '<notations><slur type="stop"/><articulations><staccato/><script/></articulations></notations>'))), 'Etude', false));
$bars = $out->getElementsByTagName('measure');
$beats = [];
foreach ($bars as $bar) {
    $sum = 0;
    foreach ($bar->getElementsByTagName('duration') as $d) {
        $sum += (int) $d->textContent;
    }
    $beats[] = $sum;
}
check('re-bars into whole 4/4 bars', $beats === [16, 16]);
check('ties a note across the barline', $out->getElementsByTagName('tied')->length === 2);
check('drops a slur stop with no start', $out->getElementsByTagName('slur')->length === 0);
check('keeps known articulations only', $out->getElementsByTagName('staccato')->length === 1 && $out->getElementsByTagName('script')->length === 0);
check('ends with a final barline', $out->getElementsByTagName('bar-style')->item(0)?->textContent === 'light-heavy');
$sharps = $note('C', 3, 2) . $note('D', 3, 2) . $note('E', 3, 2) . $note('F', 3, 2, '', '1') . $note('F', 3, 2, '', '1') . $note('G', 3, 2) . $note('A', 3, 2) . $note('F', 3, 2, '', '1') . $note('F', 3, 4, '', '1');
$sharp = $parse(EtudeXml::write(EtudeXml::read($score($sharps)), 'Etude', false));
$acc = [];
foreach ($sharp->getElementsByTagName('accidental') as $a) {
    $acc[] = $a->textContent;
}
check('writes an accidental once per bar', $acc === ['sharp', 'sharp']);
$keyed = '<attributes><key><fifths>1</fifths></key></attributes>' . str_replace($note('F', 3, 2), $note('F', 3, 2, '', '1'), $scale) . $note('G', 3, 2);
check('no accidental for a note in the key', $parse(EtudeXml::write(EtudeXml::read($score($keyed)), 'Etude', false))->getElementsByTagName('accidental')->length === 0);
$text = $parse(EtudeXml::write(EtudeXml::read($score('<direction><direction-type><words>Fast &lt;script&gt;</words></direction-type></direction>' . $scale . $note('C', 4, 2))), 'Etude', false));
check('keeps a section label as text', $text->getElementsByTagName('words')->item(0)?->textContent === 'Fast <script>');
$treble = $parse(EtudeXml::write(EtudeXml::read($score($scale . $note('C', 4, 2))), 'Etude', true));
check('treble copy uses the G clef', $treble->getElementsByTagName('sign')->item(0)?->textContent === 'G');
check('treble copy moves up an octave into the trumpet range', $treble->getElementsByTagName('octave')->item(0)?->textContent === '4');
$sample = EtudeXml::read((string) file_get_contents(dirname(__DIR__) . '/data/etude-sample.musicxml'));
check('the test-mode sample reads', count($sample) > 40);

echo "Etudes: the API call\n";
$sent = null;
$reply = static function (int $status, array $body) use (&$sent): Closure {
    return static function (string $url, array $headers, array $payload) use (&$sent, $status, $body): array {
        $sent = ['url' => $url, 'headers' => $headers, 'payload' => $payload];

        return ['status' => $status, 'body' => json_encode($body)];
    };
};
$text = (new EtudeClient('sk-test', EtudeClient::DEFAULT_MODEL, $reply(200, ['stop_reason' => 'end_turn', 'content' => [['type' => 'thinking', 'thinking' => ''], ['type' => 'text', 'text' => '<score-partwise/>']]])))->write('sys', 'user');
check('returns the text of the reply', $text === '<score-partwise/>');
check('sends the key only in its header', in_array('x-api-key: sk-test', $sent['headers'], true) && !str_contains(json_encode($sent['payload']), 'sk-test'));
check('uses the default model, low effort and fallbacks', $sent['payload']['model'] === 'claude-opus-5-5' && $sent['payload']['output_config']['effort'] === 'low' && $sent['payload']['fallbacks'] === 'default');
$throws = static function (Closure $transport): bool {
    try {
        (new EtudeClient('sk-test', 'claude-haiku-5-5', $transport))->write('s', 'u');

        return false;
    } catch (EtudeException) {
        return true;
    }
};
check('a refusal is an error', $throws($reply(200, ['stop_reason' => 'refusal', 'content' => []])));
check('a cut-off reply is an error', $throws($reply(200, ['stop_reason' => 'max_tokens', 'content' => [['type' => 'text', 'text' => '<score-partwise>']]])));
check('an API error is an error', $throws($reply(500, ['error' => ['message' => 'boom']])));
check('no fallbacks for a model without them', !isset($sent['payload']['fallbacks']));

echo "Etudes: rate limits\n";
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec((string) file_get_contents(dirname(__DIR__) . '/migrations/002_etude_requests.sql'));
$now = 1_000_000;
$limiter = new EtudeLimiter($db, 2, 3, static function () use (&$now): int {
    return $now;
});
check('lets the first etudes through', $limiter->attempt(1) === null && $limiter->attempt(1) === null);
$blocked = $limiter->attempt(1);
check('stops an account at its hourly limit', $blocked !== null && $blocked['scope'] === 'account' && $blocked['retry_after'] === 3600);
check('another account still gets one', $limiter->attempt(2) === null);
$blocked = $limiter->attempt(3);
check('stops everyone at the daily limit', $blocked !== null && $blocked['scope'] === 'global');
$now += 3601;
check('an hour later the account is blocked only by the daily limit', $limiter->attempt(1)['scope'] === 'global');
$limiter->deleteFor(1);
check('account deletion removes its rows', (int) $db->query('SELECT COUNT(*) FROM etude_requests WHERE user_id = 1')->fetchColumn() === 0);

echo "Etudes: kept jobs\n";
$db->exec((string) file_get_contents(dirname(__DIR__) . '/migrations/003_etude_jobs.sql'));
$jobs = new EtudeJobs($db, static function () use (&$now): int {
    return $now;
});
$id = 'a1b2c3d4-e5f6-4711-8899-aabbccddeeff';
check('accepts a uuid as a job id', EtudeJobs::validId($id) && !EtudeJobs::validId('short') && !EtudeJobs::validId("../x'or 1=1--aaaaaaaa"));
check('starts a job', $jobs->start($id, 7) && $jobs->get($id, 7)['status'] === 'pending');
check('a taken id cannot start again, even for another account', !$jobs->start($id, 8));
check('another account cannot see the job', $jobs->get($id, 8) === null);
$jobs->finish($id, 7, ['bass' => '<x/>', 'sections' => ['C major']]);
check('a finished job carries its etude', $jobs->get($id, 7)['status'] === 'done' && $jobs->get($id, 7)['result']['bass'] === '<x/>');
$jobs->start('b1b2c3d4-e5f6-4711-8899-aabbccddeeff', 7);
$jobs->fail('b1b2c3d4-e5f6-4711-8899-aabbccddeeff', 7, 'Too long.');
check('a failed job carries its message', $jobs->get('b1b2c3d4-e5f6-4711-8899-aabbccddeeff', 7) === ['status' => 'failed', 'result' => null, 'error' => 'Too long.']);
$jobs->start('c1b2c3d4-e5f6-4711-8899-aabbccddeeff', 7);
$now += EtudeJobs::STALE + 1;
check('a job pending too long is reported as failed', $jobs->get('c1b2c3d4-e5f6-4711-8899-aabbccddeeff', 7)['status'] === 'failed');
$now += 86400;
$jobs->start('d1b2c3d4-e5f6-4711-8899-aabbccddeeff', 9);
check('jobs older than a day are deleted', $jobs->get($id, 7) === null);
$jobs->deleteFor(9);
check('account deletion removes its jobs', $jobs->get('d1b2c3d4-e5f6-4711-8899-aabbccddeeff', 9) === null);

echo "Etudes: saved to the account\n";
$db->exec((string) file_get_contents(dirname(__DIR__) . '/migrations/004_saved_etudes.sql'));
$library = new EtudeLibrary($db, static function () use (&$now): int {
    return $now;
});
$result = ['sections' => ['C major scale, articulation "All slurred"', 'D dorian (jazz scale), one octave, mixed articulation', 'A harmonic minor scale, articulation "All tongued"', 'F major scale, articulation "All tongued"'], 'bass' => '<b/>', 'treble' => '<t/>'];
check('short names from the section lines', EtudeLibrary::names($result['sections']) === ['C major', 'D dorian', 'A harmonic minor', 'F major']);
check('a title names the first scales', EtudeLibrary::title($result['sections']) === 'Etude on C major, D dorian, A harmonic minor and 1 more'
    && EtudeLibrary::title(['C major scale, x', 'G major scale, y']) === 'Etude on C major and G major' && EtudeLibrary::title(['C major scale, x']) === 'Etude on C major');
$entry = $library->save(7, 'e1b2c3d4-e5f6-4711-8899-aabbccddeeff', $result);
check('saves an etude', $entry['id'] > 0 && $entry['names'][1] === 'D dorian' && $library->get($entry['id'], 7)['treble'] === '<t/>');
check('saving the same job again keeps one copy', $library->save(7, 'e1b2c3d4-e5f6-4711-8899-aabbccddeeff', $result)['id'] === $entry['id'] && count($library->list(7)) === 1);
check('another account cannot see or delete it', $library->get($entry['id'], 8) === null && $library->list(8) === [] && !$library->delete($entry['id'], 8));
$now += 10;
$second = $library->save(7, 'f1b2c3d4-e5f6-4711-8899-aabbccddeeff', $result);
check('lists the newest first', array_column($library->list(7), 'id') === [$second['id'], $entry['id']]);
check('deletes one', $library->delete($entry['id'], 7) && $library->get($entry['id'], 7) === null && count($library->list(7)) === 1);
$refused = static function (Closure $fn): ?int {
    try {
        $fn();

        return null;
    } catch (HttpException $e) {
        return $e->status;
    }
};
check('refuses a result without music', $refused(static fn () => $library->save(7, 'g1b2c3d4-e5f6-4711-8899-aabbccddeeff', ['sections' => ['C major scale, x']])) === 422);
for ($i = 0; $i < EtudeLibrary::MAX; $i++) {
    $library->save(9, sprintf('job-%04d-aaaaaaaaaaaaaaaa', $i), $result);
}
check('keeps up to the limit', count($library->list(9)) === EtudeLibrary::MAX);
check('refuses one more past the limit', $refused(static fn () => $library->save(9, 'job-over-aaaaaaaaaaaaaaaa', $result)) === 409);
$library->deleteFor(9);
check('account deletion removes its saved etudes', $library->list(9) === [] && count($library->list(7)) === 1);

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
