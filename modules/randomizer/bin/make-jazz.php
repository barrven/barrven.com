<?php

declare(strict_types=1);

/**
 * Write the jazz scale MusicXML files (bass and treble clef) and data/jazz.json, which the page reads.
 *
 *   php modules/randomizer/bin/make-jazz.php            writes data/mxml/jazz-*.musicxml and data/jazz.json
 *   php modules/randomizer/bin/make-jazz.php --check    also checks every file is well-formed and in tune
 *
 * Each scale goes up one octave and back down, in eighth notes. Scales built on a seventh chord also get an
 * arpeggio of that chord (root, 3rd, 5th, 7th, up and down). The root is spelled the way that needs the fewest
 * accidentals (C# Dorian rather than Db Dorian), and the key signature is whichever fits the scale best.
 * Bass clef files sit with the root between E2 and D#3 like the existing scales; treble clef files (written for
 * B-flat trumpet) start on the lowest root at or above written F#3, so the top is never above F5.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

const STEPS = ['C' => 0, 'D' => 2, 'E' => 4, 'F' => 5, 'G' => 7, 'A' => 9, 'B' => 11];
const LETTERS = ['C', 'D', 'E', 'F', 'G', 'A', 'B'];
const ACCIDENTALS = [2 => 'double-sharp', 1 => 'sharp', 0 => 'natural', -1 => 'flat', -2 => 'flat-flat'];
const BASS_LOW = 40;     // lowest written root in bass clef (E2)
const TREBLE_LOW = 54;   // written F#3, the lowest note of a B-flat trumpet

/** Every way a root can be spelled, by pitch class. */
const ROOTS = [
    0 => [['C', 0]], 1 => [['C', 1], ['D', -1]], 2 => [['D', 0]], 3 => [['D', 1], ['E', -1]], 4 => [['E', 0]],
    5 => [['F', 0]], 6 => [['F', 1], ['G', -1]], 7 => [['G', 0]], 8 => [['G', 1], ['A', -1]], 9 => [['A', 0]],
    10 => [['A', 1], ['B', -1]], 11 => [['B', 0]],
];

/**
 * id => label, notes as [letter steps above the root, semitones above the root], and optionally the 7th chord
 * built on it (label, semitones of root-3rd-5th-7th). The chord notes are the scale's own 1st, 3rd, 5th and 7th.
 */
const SCALES = [
    'dorian' => ['Dorian', [[0, 0], [1, 2], [2, 3], [3, 5], [4, 7], [5, 9], [6, 10]], ['Minor 7th', 'm7', [0, 3, 7, 10]]],
    'phrygian' => ['Phrygian', [[0, 0], [1, 1], [2, 3], [3, 5], [4, 7], [5, 8], [6, 10]], ['Minor 7th', 'm7', [0, 3, 7, 10]]],
    'lydian' => ['Lydian', [[0, 0], [1, 2], [2, 4], [3, 6], [4, 7], [5, 9], [6, 11]], ['Major 7th', 'maj7', [0, 4, 7, 11]]],
    'mixolydian' => ['Mixolydian', [[0, 0], [1, 2], [2, 4], [3, 5], [4, 7], [5, 9], [6, 10]], ['Dominant 7th', '7', [0, 4, 7, 10]]],
    'aeolian' => ['Aeolian (natural minor)', [[0, 0], [1, 2], [2, 3], [3, 5], [4, 7], [5, 8], [6, 10]], ['Minor 7th', 'm7', [0, 3, 7, 10]]],
    'locrian' => ['Locrian', [[0, 0], [1, 1], [2, 3], [3, 5], [4, 6], [5, 8], [6, 10]], ['Half-diminished 7th', 'm7b5', [0, 3, 6, 10]]],
    'lydian-dominant' => ['Lydian dominant', [[0, 0], [1, 2], [2, 4], [3, 6], [4, 7], [5, 9], [6, 10]], ['Dominant 7th', '7', [0, 4, 7, 10]]],
    'altered' => ['Altered', [[0, 0], [1, 1], [2, 3], [2, 4], [4, 6], [5, 8], [6, 10]], null],
    'whole-tone' => ['Whole tone', [[0, 0], [1, 2], [2, 4], [3, 6], [4, 8], [6, 10]], ['Augmented 7th', '7#5', [0, 4, 8, 10]]],
    'diminished-half-whole' => ['Diminished (half-whole)', [[0, 0], [1, 1], [2, 3], [2, 4], [3, 6], [4, 7], [5, 9], [6, 10]], ['Dominant 7th', '7', [0, 4, 7, 10]]],
    'diminished-whole-half' => ['Diminished (whole-half)', [[0, 0], [1, 2], [2, 3], [3, 5], [4, 6], [5, 8], [5, 9], [6, 11]], ['Diminished 7th', 'dim7', [0, 3, 6, 9]]],
    'bebop-dominant' => ['Bebop dominant', [[0, 0], [1, 2], [2, 4], [3, 5], [4, 7], [5, 9], [6, 10], [6, 11]], ['Dominant 7th', '7', [0, 4, 7, 10]]],
    'bebop-major' => ['Bebop major', [[0, 0], [1, 2], [2, 4], [3, 5], [4, 7], [5, 8], [5, 9], [6, 11]], ['Major 7th', 'maj7', [0, 4, 7, 11]]],
    'blues' => ['Blues', [[0, 0], [2, 3], [3, 5], [4, 6], [4, 7], [6, 10]], null],
    'minor-pentatonic' => ['Minor pentatonic', [[0, 0], [2, 3], [3, 5], [4, 7], [6, 10]], null],
    'major-pentatonic' => ['Major pentatonic', [[0, 0], [1, 2], [2, 4], [4, 7], [5, 9]], null],
];

$check = in_array('--check', $argv, true);
$dir = dirname(__DIR__) . '/data/mxml';
$manifest = [];
$files = 0;
$problems = [];

foreach (SCALES as $id => [$label, $degrees, $chord]) {
    $entry = ['id' => $id, 'label' => $label, 'chord' => $chord === null ? null : ['label' => $chord[0], 'symbol' => $chord[1]], 'roots' => []];
    for ($pc = 0; $pc < 12; $pc++) {
        [$letter, $alter] = bestRoot($pc, $degrees);
        $name = $letter . ['-1' => '♭', '0' => '', '1' => '♯'][(string) $alter];
        $slug = $letter . ['-1' => '-flat', '0' => '', '1' => '-sharp'][(string) $alter];
        $entry['roots'][] = ['pc' => $pc, 'name' => $name, 'slug' => $slug];

        foreach (['bass', 'treble'] as $clef) {
            $suffix = $clef === 'treble' ? '-treble' : '';
            $scaleXml = scaleXml($name, $label, $letter, $alter, $pc, $degrees, $clef);
            write("$dir/jazz-$id-$slug$suffix.musicxml", $scaleXml);
            $files++;
            if ($chord !== null) {
                $chordXml = chordXml($name, $chord, $letter, $alter, $pc, $degrees, $clef);
                write("$dir/jazz-$id-$slug-chord$suffix.musicxml", $chordXml);
                $files++;
            }
            if ($check) {
                $problems = array_merge($problems, verify("$id $name $clef", $scaleXml, expectedScale($pc, $degrees), $clef));
                if ($chord !== null) {
                    $problems = array_merge($problems, verify("$id $name chord $clef", $chordXml, expectedChord($pc, $chord[2]), $clef));
                }
            }
        }
    }
    $manifest[] = $entry;
}

file_put_contents(dirname(__DIR__) . '/data/jazz.json', json_encode(['types' => $manifest], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n");
echo "Wrote $files files and data/jazz.json for " . count(SCALES) . " scale types.\n";

if ($check) {
    foreach ($problems as $p) {
        echo "PROBLEM: $p\n";
    }
    echo $problems === [] ? "All files are well-formed and in tune.\n" : count($problems) . " problems.\n";
    exit($problems === [] ? 0 : 1);
}

// --- Spelling ---

/** The scale's notes spelled from a root: [step letter, alter, letters above the root]. @return list<array{0:string,1:int}> */
function spell(string $letter, int $alter, int $pc, array $degrees): array
{
    $rootIndex = array_search($letter, LETTERS, true);
    $out = [];
    foreach ($degrees as [$steps, $semis]) {
        $l = LETTERS[($rootIndex + $steps) % 7];
        $target = ($pc + $semis) % 12;
        $diff = (($target - STEPS[$l]) % 12 + 12) % 12;
        $out[] = [$l, $diff > 6 ? $diff - 12 : $diff];
    }

    return $out;
}

/** @return array{0: int, 1: int} the key signature that needs the fewest marks, and how many marks that is */
function bestKey(array $notes): array
{
    $best = [0, 0];
    $bestScore = PHP_INT_MAX;
    for ($f = -7; $f <= 7; $f++) {
        $state = keyState($f);
        $marks = 0;
        foreach ($notes as [$l, $a]) {
            $marks += $state[$l] !== $a ? 1 : 0;
        }
        if ($marks * 10 + abs($f) < $bestScore) {
            $bestScore = $marks * 10 + abs($f);
            $best = [$f, $marks];
        }
    }

    return $best;
}

/** Spelling of the root that gives the plainest notation. @return array{0: string, 1: int} */
function bestRoot(int $pc, array $degrees): array
{
    $best = null;
    $bestCost = PHP_INT_MAX;
    foreach (ROOTS[$pc] as [$letter, $alter]) {
        $notes = spell($letter, $alter, $pc, $degrees);
        $doubles = count(array_filter($notes, static fn (array $n): bool => abs($n[1]) >= 2));
        [$fifths, $marks] = bestKey($notes);
        $cost = $doubles * 1000 + $marks * 10 + abs($fifths);
        if ($cost < $bestCost) {
            $bestCost = $cost;
            $best = [$letter, $alter];
        }
    }

    return $best;
}

/** Alteration of each step from a key signature. @return array<string, int> */
function keyState(int $fifths): array
{
    $state = array_fill_keys(LETTERS, 0);
    $sharps = ['F', 'C', 'G', 'D', 'A', 'E', 'B'];
    for ($i = 0; $i < abs($fifths); $i++) {
        $state[$fifths > 0 ? $sharps[$i] : $sharps[6 - $i]] = $fifths > 0 ? 1 : -1;
    }

    return $state;
}

// --- Building the notes ---

/** Lowest MIDI note with this pitch class at or above the floor. */
function startMidi(int $pc, string $clef): int
{
    $floor = $clef === 'treble' ? TREBLE_LOW : BASS_LOW;

    return $floor + (($pc - $floor) % 12 + 12) % 12;
}

/**
 * One note: its spelling and octave, from the root's spelling, how far above it in letters and in semitones.
 *
 * @return array{step: string, alter: int, octave: int}
 */
function note(string $letter, int $alter, int $start, int $steps, int $semis): array
{
    $rootIndex = array_search($letter, LETTERS, true);
    $l = LETTERS[($rootIndex + $steps) % 7];
    $rootOctave = intdiv($start - STEPS[$letter] - $alter, 12) - 1;
    $octave = $rootOctave + intdiv($rootIndex + $steps, 7);
    $alterOut = $start + $semis - (STEPS[$l] + 12 * ($octave + 1));

    return ['step' => $l, 'alter' => $alterOut, 'octave' => $octave];
}

function scaleXml(string $rootName, string $label, string $letter, int $alter, int $pc, array $degrees, string $clef): string
{
    $start = startMidi($pc, $clef);
    $up = [];
    foreach ($degrees as [$steps, $semis]) {
        $up[] = note($letter, $alter, $start, $steps, $semis);
    }
    $up[] = note($letter, $alter, $start, 7, 12);                    // the octave
    $down = [];
    for ($i = count($degrees) - 1; $i >= 1; $i--) {
        $down[] = $up[$i];
    }
    $eighths = array_merge($up, $down);
    $final = $up[0];

    [$fifths] = bestKey(spell($letter, $alter, $pc, $degrees));

    return document("$rootName $label Scale", "$rootName $label", $fifths, $clef, $eighths, $final);
}

function chordXml(string $rootName, array $chord, string $letter, int $alter, int $pc, array $degrees, string $clef): string
{
    $start = startMidi($pc, $clef);
    // The scale's 1st, 3rd, 5th and 7th: the scale's own notes, whatever their spelling
    $tones = [];
    foreach ($chord[2] as $semis) {
        foreach ($degrees as [$steps, $s]) {
            if ($s === $semis) {
                $tones[] = note($letter, $alter, $start, $steps, $semis);
                break;
            }
        }
    }
    $top = note($letter, $alter, $start, 7, 12);
    $eighths = array_merge($tones, [$top], [$tones[3], $tones[2], $tones[1]]);
    [$fifths] = bestKey(spell($letter, $alter, $pc, $degrees));

    return document("$rootName {$chord[0]} Arpeggio", "$rootName {$chord[0]} Arpeggio", $fifths, $clef, $eighths, $tones[0]);
}

/** The whole MusicXML document, laid out like the existing files. */
function document(string $title, string $words, int $fifths, string $clef, array $eighths, array $final): string
{
    $nl = "\r\n";
    $clefXml = $clef === 'treble' ? '<clef><sign>G</sign><line>2</line></clef>' : '<clef><sign>F</sign><line>4</line></clef>';
    $head = '<?xml version="1.0" encoding="UTF-8"?>' . $nl
        . '<!DOCTYPE score-partwise PUBLIC "-//Recordare//DTD MusicXML 4.0 Partwise//EN" "http://www.musicxml.org/dtds/partwise.dtd">' . $nl
        . '<score-partwise version="4.0">' . $nl
        . '<work><work-title>' . esc($title) . '</work-title></work>' . $nl
        . '<part-list><score-part id="P1"><part-name>' . ($clef === 'treble' ? 'Trumpet' : 'Bass') . '</part-name></score-part></part-list>' . $nl
        . '<part id="P1">' . $nl;

    $count = count($eighths);
    $leftover = $count % 8;                      // eighths in the last measure before the final note
    $measures = [];
    $state = keyState($fifths);
    $at = 0;
    $m = 0;
    while ($at < $count) {
        $size = min(8, $count - $at);
        $state = keyState($fifths);
        $body = '';
        for ($k = 0; $k < $size; $k++) {
            $beam = $size === 1 ? null : beamRole($k, $size);
            $body .= noteXml($eighths[$at++], 3, 'eighth', false, $beam, $state);
        }
        $measures[] = ['body' => $body, 'first' => $m++ === 0];
    }

    // The final note fills what is left of the bar: a quarter, a half or a dotted half, or a half and a rest
    $beats = $leftover / 2;
    if ($leftover === 0) {
        $state = keyState($fifths);
        $measures[] = ['body' => noteXml($final, 12, 'half', false, null, $state) . '<note><rest/><duration>12</duration><voice>1</voice><type>half</type></note>', 'first' => false];
    } else {
        $remaining = 4 - $beats;
        [$dur, $type, $dot] = $remaining >= 3 ? [18, 'half', true] : ($remaining >= 2 ? [12, 'half', false] : [6, 'quarter', false]);
        $last = count($measures) - 1;
        $measures[$last]['body'] .= noteXml($final, $dur, $type, $dot, null, $state);
    }

    $out = '';
    foreach ($measures as $i => $meas) {
        $prefix = '<measure number="' . ($i + 1) . '">';
        if ($meas['first']) {
            $prefix .= '<attributes><divisions>6</divisions><key><fifths>' . $fifths . '</fifths></key><time><beats>4</beats><beat-type>4</beat-type></time>'
                . $clefXml . '</attributes><direction placement="above"><direction-type><words font-weight="bold">' . esc($words) . '</words></direction-type></direction>';
        }
        $suffix = $i === count($measures) - 1 ? '<barline location="right"><bar-style>light-heavy</bar-style></barline>' : '';
        $out .= $prefix . $meas['body'] . $suffix . '</measure>' . $nl;
    }

    return $head . $out . '</part>' . $nl . '</score-partwise>' . $nl;
}

/** begin / continue / end for the k-th eighth of a bar, beamed in groups of four. */
function beamRole(int $k, int $size): ?string
{
    $groupStart = intdiv($k, 4) * 4;
    $groupSize = min(4, $size - $groupStart);
    if ($groupSize === 1) {
        return null;
    }
    $i = $k - $groupStart;

    return $i === 0 ? 'begin' : ($i === $groupSize - 1 ? 'end' : 'continue');
}

function noteXml(array $n, int $duration, string $type, bool $dot, ?string $beam, array &$state): string
{
    $key = $n['step'] . $n['octave'];
    $current = $state[$key] ?? $state[$n['step']];
    $accidental = '';
    if ($n['alter'] !== $current) {
        $accidental = '<accidental>' . ACCIDENTALS[$n['alter']] . '</accidental>';
        $state[$key] = $n['alter'];
    }

    return '<note><pitch><step>' . $n['step'] . '</step>' . ($n['alter'] !== 0 ? '<alter>' . $n['alter'] . '</alter>' : '')
        . '<octave>' . $n['octave'] . '</octave></pitch><duration>' . $duration . '</duration><voice>1</voice><type>' . $type . '</type>'
        . ($dot ? '<dot/>' : '') . $accidental . ($beam !== null ? '<beam number="1">' . $beam . '</beam>' : '') . '</note>';
}

function esc(string $s): string
{
    return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

function write(string $path, string $xml): void
{
    file_put_contents($path, $xml);
}

// --- Checking ---

/** @return list<int> semitones above the root, in playing order */
function expectedScale(int $pc, array $degrees): array
{
    $up = array_map(static fn (array $d): int => $d[1], $degrees);
    $up[] = 12;
    $down = array_reverse(array_slice($up, 1, count($up) - 2));

    return array_merge($up, $down, [0]);
}

/** @return list<int> */
function expectedChord(int $pc, array $semis): array
{
    return [$semis[0], $semis[1], $semis[2], $semis[3], 12, $semis[3], $semis[2], $semis[1], 0];
}

/** @return list<string> */
function verify(string $what, string $xml, array $expected, string $clef): array
{
    $problems = [];
    $doc = new DOMDocument();
    if (!@$doc->loadXML($xml)) {
        return ["$what: not well-formed XML"];
    }
    $midis = [];
    foreach ($doc->getElementsByTagName('note') as $note) {
        $step = $note->getElementsByTagName('step')->item(0);
        if ($step === null) {
            continue;
        }
        $alter = $note->getElementsByTagName('alter')->item(0);
        $midis[] = STEPS[$step->textContent] + (int) ($alter?->textContent ?? 0) + 12 * ((int) $note->getElementsByTagName('octave')->item(0)->textContent + 1);
    }
    $root = $midis[0] ?? 0;
    $relative = array_map(static fn (int $m): int => $m - $root, $midis);
    if ($relative !== $expected) {
        $problems[] = "$what: notes are " . implode(',', $relative) . ' but should be ' . implode(',', $expected);
    }
    $low = $clef === 'treble' ? TREBLE_LOW : BASS_LOW;
    if ($root < $low || $root > $low + 11) {
        $problems[] = "$what: root $root is outside $low to " . ($low + 11);
    }

    return $problems;
}
