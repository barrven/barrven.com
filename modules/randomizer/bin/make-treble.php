<?php

declare(strict_types=1);

/**
 * Write a treble-clef copy (for B-flat trumpet) of every bass-clef MusicXML file in data/mxml.
 *
 *   php modules/randomizer/bin/make-treble.php            writes data/mxml/<name>-treble.musicxml
 *   php modules/randomizer/bin/make-treble.php --check    rebuilds the bass files and compares them with the originals
 *
 * The key names are written keys, so the notes keep their spelling and key signature. Each file is moved
 * by whole octaves to sit as low as the trumpet allows (lowest written note F#3), and if the top would then
 * pass the comfortable ceiling (written C6) the shape is shortened instead:
 *   scales:    two octaves, else an octave and a fourth, else one octave plus a seventh... (see SCALE_PEAKS)
 *   arpeggios: two octaves, else one octave.
 * The articulation, beaming, slurs, triplets and accidentals are rebuilt from the original file, so the
 * result renders like the bass one. --check proves that on every original.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

const LOW = 54;   // written F#3, the lowest note of a B-flat trumpet
const HIGH = 84;  // written C6
const SCALE_PEAKS = [14, 10, 6];   // steps above the tonic at the top of the scale: 2 octaves, 1 octave + 4th, 7th
const STEPS = ['C' => 0, 'D' => 2, 'E' => 4, 'F' => 5, 'G' => 7, 'A' => 9, 'B' => 11];
const ACCIDENTALS = [2 => 'double-sharp', 1 => 'sharp', 0 => 'natural', -1 => 'flat', -2 => 'flat-flat'];

$dir = dirname(__DIR__) . '/data/mxml';
$check = in_array('--check', $argv, true);

$files = glob($dir . '/*.musicxml') ?: [];
// The jazz files come from make-jazz.php, which writes their treble copies itself
$files = array_values(array_filter($files, static fn (string $f): bool => !str_ends_with($f, '-treble.musicxml') && !str_starts_with(basename($f), 'jazz-')));
sort($files);

$bad = 0;
$written = 0;
$short = ['scale' => 0, 'arpeggio' => 0, 'seventh' => 0];
$low = PHP_INT_MAX;
$high = 0;

foreach ($files as $file) {
    $name = basename($file, '.musicxml');
    $src = parse((string) file_get_contents($file));
    $kind = str_ends_with($name, '-arpeggio') ? 'arpeggio' : (preg_match('/-(dom7|dim7)$/', $name) ? 'seventh' : 'scale');

    if ($check) {
        $out = build($src, $kind, null, 0, false);
        if ($out !== $src['raw']) {
            $bad++;
            echo "DIFFERENT: $name\n";
            if ($bad <= 2) {
                $a = $src['raw'];
                $i = 0;
                while ($i < strlen($a) && $i < strlen($out) && $a[$i] === $out[$i]) {
                    $i++;
                }
                echo '  original: ' . substr($a, max(0, $i - 60), 160) . "\n  rebuilt:  " . substr($out, max(0, $i - 60), 160) . "\n";
            }
        }
        continue;
    }

    [$option, $shift] = choose($src, $kind);
    if ($option !== 0) {
        $short[$kind]++;
    }
    $out = build($src, $kind, $option, $shift, true);
    file_put_contents($dir . "/$name-treble.musicxml", $out);
    $written++;
    foreach (pitches($out) as $midi) {
        $low = min($low, $midi);
        $high = max($high, $midi);
    }
}

if ($check) {
    echo count($files) . " files, $bad rebuilt differently.\n";
    exit($bad === 0 ? 0 : 1);
}

echo "Wrote $written treble files. Shortened: {$short['scale']} scales, {$short['arpeggio']} arpeggios, {$short['seventh']} seventh arpeggios.\n";
echo 'Range of all notes: ' . midiName($low) . ' to ' . midiName($high) . "\n";

// --- Reading a file ---

/** @return array{raw: string, nl: string, head: string, notes: list<array<string, mixed>>, tail: string, fifths: int, measureSizes: list<int>} */
function parse(string $raw): array
{
    $nl = str_contains($raw, "\r\n") ? "\r\n" : "\n";
    preg_match('~^(.*?)(<measure number="1">.*?)(?=<note>)~s', $raw, $m);
    $head = $m[1];
    $firstPrefix = $m[2];                      // measure 1 start, attributes and direction
    preg_match('~<fifths>(-?\d+)</fifths>~', $raw, $f);

    preg_match_all('~<measure number="\d+">(.*?)</measure>~s', $raw, $measures);
    $notes = [];
    $sizes = [];
    foreach ($measures[1] as $body) {
        preg_match_all('~<note>.*?</note>~s', $body, $n);
        $sizes[] = count($n[0]);
        foreach ($n[0] as $xml) {
            $notes[] = parseNote($xml);
        }
    }
    preg_match('~</note>(<barline.*?</barline>)</measure>~s', $raw, $b);
    $tail = substr($raw, (int) strrpos($raw, '</part>'));

    return [
        'raw' => $raw, 'nl' => $nl, 'head' => $head . $firstPrefix, 'notes' => $notes,
        'tail' => $tail, 'fifths' => (int) $f[1], 'measureSizes' => $sizes, 'barline' => $b[1],
    ];
}

/** @return array<string, mixed> */
function parseNote(string $xml): array
{
    preg_match('~^<note>(<pitch>.*?</pitch>|<rest/>)(<duration>.*?</type>)(<accidental>.*?</accidental>)?(.*)</note>$~s', $xml, $m);
    $note = ['rest' => $m[1] === '<rest/>', 'middle' => $m[2], 'rest_xml' => $m[4]];
    if (!$note['rest']) {
        preg_match('~<step>(.)</step>(?:<alter>(-?\d)</alter>)?<octave>(\d)</octave>~', $m[1], $p);
        $note += ['step' => $p[1], 'alter' => (int) ($p[2] ?? 0), 'octave' => (int) $p[3]];
    }

    return $note;
}

function midi(array $n): int
{
    return STEPS[$n['step']] + $n['alter'] + 12 * ($n['octave'] + 1);
}

/** @return list<int> */
function pitches(string $xml): array
{
    preg_match_all('~<step>(.)</step>(?:<alter>(-?\d)</alter>)?<octave>(\d)</octave>~', $xml, $m, PREG_SET_ORDER);

    return array_map(static fn (array $p): int => STEPS[$p[1]] + (int) ($p[2] !== '' ? $p[2] : 0) + 12 * ((int) $p[3] + 1), $m);
}

function midiName(int $midi): string
{
    return ['C', 'C#', 'D', 'D#', 'E', 'F', 'F#', 'G', 'G#', 'A', 'A#', 'B'][$midi % 12] . (intdiv($midi, 12) - 1);
}

// --- Choosing the shape and the octave ---

/**
 * Which note indices of the original make the new shape, for option 0 (the whole file) or a shorter one.
 *
 * @return list<int>
 */
function indices(array $src, string $kind, int $option): array
{
    $pitched = array_keys(array_filter($src['notes'], static fn (array $n): bool => !$n['rest']));
    $n = count($pitched);
    if ($kind === 'scale') {
        $m = $option === 0 ? intdiv($n - 1, 2) : $option;

        return array_merge(range(0, $m), range($n - $m, $n - 1));
    }
    if ($option === 0) {
        return $pitched;
    }

    return $kind === 'arpeggio'
        ? [0, 1, 2, $n - 4, $n - 3, $n - 2, $n - 1]            // R 3 5 R' 5 3 R
        : [0, 1, 2, 3, 4, $n - 4, $n - 3, $n - 2, $n - 1];     // R 3 5 7 R' 7 5 3 R
}

/** @return array{0: int, 1: int} the option (0 = whole file) and the octave shift to use */
function choose(array $src, string $kind): array
{
    $options = $kind === 'scale' ? [0, 10, 6] : [0, 1];
    foreach ($options as $option) {
        $midis = array_map(static fn (int $i): int => midi($src['notes'][$i]), indices($src, $kind, $option));
        $shift = (int) ceil((LOW - min($midis)) / 12);
        if (max($midis) + 12 * $shift <= HIGH) {
            return [$option, $shift];
        }
    }
    fwrite(STDERR, "Nothing fits the trumpet range for a $kind starting on " . midiName(midi($src['notes'][0])) . "\n");
    exit(1);
}

// --- Writing a file ---

/**
 * @param int|null $option shape (null = the original's own layout, for --check)
 */
function build(array $src, string $kind, ?int $option, int $shift, bool $treble): string
{
    $nl = $src['nl'];
    $notes = $src['notes'];
    $restNote = null;
    foreach ($notes as $n) {
        if ($n['rest']) {
            $restNote = $n;
        }
    }

    $idx = indices($src, $kind, $option ?? 0);
    $count = count($idx);
    $final = $count - 1;

    // Which original note supplies each new note's beam, slur and tuplet marks
    $pitchedAll = array_keys(array_filter($notes, static fn (array $n): bool => !$n['rest']));
    $originalFinal = end($pitchedAll);
    $allSlurred = $kind === 'scale' && str_contains($notes[0]['rest_xml'], 'slur type="start"');
    $markFrom = static function (int $j) use ($kind, $allSlurred, $final, $originalFinal): int {
        if ($j === $final) {
            return $originalFinal;
        }
        if ($kind === 'scale') {
            return $allSlurred && $j >= 4 ? 4 + ($j % 4) : $j % 4;
        }

        return $j;
    };

    // Measure layout
    if ($kind === 'scale') {
        $sizes = [];
        for ($left = $count - 1; $left > 0; $left -= 8) {
            $sizes[] = min(8, $left);
        }
        $sizes[count($sizes) - 1]++;
    } elseif ($option === 0 || $option === null) {
        $sizes = array_map(static fn (int $s): int => $s, $src['measureSizes']);
    } else {
        $sizes = $kind === 'arpeggio' ? [$count] : [8, 2];
    }
    $withRest = $restNote !== null && !($kind === 'arpeggio' && $option === 1);

    $state = [];
    $out = [];
    $at = 0;
    foreach ($sizes as $mi => $size) {
        $state = keyState($src['fifths']);
        $body = '';
        for ($k = 0; $k < $size; $k++) {
            if ($at >= $count) {
                if ($restNote !== null && $withRest) {
                    $body .= '<note><rest/>' . $restNote['middle'] . $restNote['rest_xml'] . '</note>';
                }
                break;
            }
            $j = $at++;
            $p = $notes[$idx[$j]];
            $mark = $notes[$markFrom($j)];
            $p['octave'] += $shift;
            $body .= noteXml($p, $mark, $state);
        }
        $out[] = ($mi === 0 ? '' : '<measure number="' . ($mi + 1) . '">') . $body . ($mi === count($sizes) - 1 ? $src['barline'] : '') . '</measure>';
    }

    $head = $src['head'];
    if ($treble) {
        $head = str_replace(['<clef><sign>F</sign><line>4</line></clef>', '<part-name>Bass</part-name>'],
            ['<clef><sign>G</sign><line>2</line></clef>', '<part-name>Trumpet</part-name>'], $head);
    }

    return $head . implode($nl, $out) . $nl . $src['tail'];
}

/** The note as XML, with the accidental it needs given what this measure has already shown. */
function noteXml(array $pitch, array $mark, array &$state): string
{
    $key = $pitch['step'] . $pitch['octave'];
    $current = $state[$key] ?? $state[$pitch['step']];
    $accidental = '';
    if ($pitch['alter'] !== $current) {
        $accidental = '<accidental>' . ACCIDENTALS[$pitch['alter']] . '</accidental>';
        $state[$key] = $pitch['alter'];
    }
    $pitchXml = '<pitch><step>' . $pitch['step'] . '</step>'
        . ($pitch['alter'] !== 0 ? '<alter>' . $pitch['alter'] . '</alter>' : '')
        . '<octave>' . $pitch['octave'] . '</octave></pitch>';

    return '<note>' . $pitchXml . $mark['middle'] . $accidental . $mark['rest_xml'] . '</note>';
}

/** Alteration of each step from the key signature. @return array<string, int> */
function keyState(int $fifths): array
{
    $state = array_fill_keys(array_keys(STEPS), 0);
    $sharps = ['F', 'C', 'G', 'D', 'A', 'E', 'B'];
    for ($i = 0; $i < abs($fifths); $i++) {
        $state[$fifths > 0 ? $sharps[$i] : $sharps[6 - $i]] = $fifths > 0 ? 1 : -1;
    }

    return $state;
}
