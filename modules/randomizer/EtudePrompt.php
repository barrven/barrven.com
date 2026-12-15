<?php

declare(strict_types=1);

namespace Modules\Randomizer;

use Core\HttpException;

/**
 * What an etude is asked to contain, and the prompt for it.
 *
 * The page sends the scales of its Custom set (the same objects builder.js keeps). Every field is checked
 * against the fixed lists below (the ones randomizer.js uses) and data/jazz.json, and the prompt is written
 * here from those lists, so no text from the request ever reaches the model.
 */
final class EtudePrompt
{
    public const MAX_SCALES = 12;

    public const KEYS = [
        'A minor', 'E minor', 'B minor', 'F♯ minor', 'C♯ minor', 'G♯ minor', 'A♭ minor', 'E♭ minor', 'A♯ minor',
        'B♭ minor', 'D minor', 'G minor', 'C minor', 'F minor', 'D♯ minor', 'C major', 'G major', 'D major', 'A major',
        'E major', 'B major', 'F♯ major', 'C♯ major', 'F major', 'B♭ major', 'E♭ major', 'A♭ major', 'D♭ major',
        'G♭ major', 'C♭ major',
    ];
    public const FORMS = ['Harmonic', 'Melodic'];
    public const ARTICULATIONS = [
        'All slurred', 'All tongued', '2 slurred, 2 tongued', '2 tongued, 2 slurred', '2 slurred, 2 slurred',
        '3 slurred, 1 tongued', '1 tongued, 3 slurred', '1 tongued, 2 slurred, 1 tongued',
    ];
    public const ARPEGGIOS = ['Arpeggio', 'Dominant 7th', 'Diminished 7th'];

    /** How freely the scales are treated, from 0 (written straight out) to MAX_VARIATION (highly varied). */
    public const MAX_VARIATION = 4;
    public const DEFAULT_VARIATION = 2;
    public const VARIATION_LABELS = ['Plain', 'A little varied', 'Varied', 'Very varied', 'Highly varied'];

    /** What each variation level asks of the model. */
    private const VARIATION = [
        0 => 'Variation level 0 of 4 (plain): this is a plain exercise, not a composition. In each section, write the '
            . 'scale straight up and straight down over its range, then the arpeggio straight up and straight down, all '
            . 'in steady eighth notes, with the section\'s articulation pattern. No sequences, turns, patterns, rhythmic '
            . 'changes, added notes or melody. End each section on its tonic as a half note followed by a rest. This '
            . 'overrides any wish to make it musical.',
        1 => 'Variation level 1 of 4 (a little varied): mostly write each scale and arpeggio straight up and down in '
            . 'steady eighth notes, with one simple pattern per section (for example the scale in groups of four, or in '
            . 'thirds, once), and the occasional quarter note at the end of a phrase.',
        2 => 'Variation level 2 of 4 (varied): play each scale in running notes (mostly eighths, some sixteenths if it '
            . 'suits), ascending and descending, in sequences, turns or broken patterns, over its full range in the '
            . 'instrument\'s range, and work the arpeggio into it, in clear musical phrases.',
        3 => 'Variation level 3 of 4 (very varied): use varied patterns: sequences in thirds and fourths, turns, changes '
            . 'of direction and register, arpeggio inversions and broken chords woven through the scale, and mixed '
            . 'rhythms (sixteenths, dotted rhythms, the odd syncopation). Every note of each scale and arpeggio must '
            . 'still be played, and the articulation pattern still applies to the running passages.',
        4 => 'Variation level 4 of 4 (highly varied): be inventive. Every note of each scale and arpeggio must still '
            . 'appear, but in unexpected, interesting patterns: interval sequences, wide leaps, inversions, rhythmic '
            . 'displacement and syncopation, motifs that come back and develop from section to section, contrasts of '
            . 'register and dynamics. It must stay playable, and the articulation pattern still applies to the running '
            . 'passages.',
    ];

    /** @param list<string> $sections one line per scale, in order */
    private function __construct(public readonly array $sections, public readonly int $variation = self::DEFAULT_VARIATION)
    {
    }

    /**
     * @param mixed $scales the request's `scales`
     * @param array<string,mixed> $jazz data/jazz.json
     * @param mixed $variation the request's `variation`: a whole number 0 to MAX_VARIATION (missing means the default)
     * @throws HttpException 422 for anything that isn't a scale the page can make
     */
    public static function fromRequest(mixed $scales, array $jazz, mixed $variation = null): self
    {
        $variation ??= self::DEFAULT_VARIATION;
        if (!is_int($variation) || $variation < 0 || $variation > self::MAX_VARIATION) {
            throw new HttpException(422, 'Choose how varied the etude should be.');
        }
        if (!is_array($scales) || !array_is_list($scales) || $scales === []) {
            throw new HttpException(422, 'Make a set first: the etude uses its scales.');
        }
        if (count($scales) > self::MAX_SCALES) {
            throw new HttpException(422, 'An etude can use up to ' . self::MAX_SCALES . ' scales. Make a smaller set.');
        }

        $types = [];
        foreach ($jazz['types'] ?? [] as $type) {
            if (is_array($type) && is_string($type['id'] ?? null)) {
                $types[$type['id']] = $type;
            }
        }

        $sections = [];
        foreach ($scales as $item) {
            if (!is_array($item)) {
                throw new HttpException(422, 'That set could not be read. Make a new set and try again.');
            }
            $sections[] = isset($item['jazz']) ? self::jazzLine($item, $types) : self::scaleLine($item);
        }

        return new self($sections, $variation);
    }

    /** @param array<string,mixed> $item */
    private static function scaleLine(array $item): string
    {
        $key = $item['key'] ?? null;
        $form = $item['form'] ?? null;
        $articulation = $item['articulation'] ?? null;
        $arpeggio = $item['arpeggio'] ?? null;
        $minor = is_string($key) && str_ends_with($key, 'minor');
        if (!in_array($key, self::KEYS, true) || !in_array($articulation, self::ARTICULATIONS, true)
            || ($minor ? !in_array($form, self::FORMS, true) : $form !== null)
            || ($arpeggio !== null && !in_array($arpeggio, self::ARPEGGIOS, true))) {
            throw new HttpException(422, 'That set could not be read. Make a new set and try again.');
        }

        $name = $minor ? str_replace(' minor', ' ' . strtolower((string) $form) . ' minor', $key) : $key;
        $line = "$name scale, articulation \"$articulation\"";
        if ($arpeggio === 'Arpeggio') {
            $line .= ", with the $key arpeggio (tonic triad)";
        } elseif ($arpeggio === 'Dominant 7th') {
            $line .= ", with the dominant 7th arpeggio built on the 5th degree of $key";
        } elseif ($arpeggio === 'Diminished 7th') {
            $line .= ", with the diminished 7th arpeggio built on the leading tone (raised 7th degree) of $key";
        }

        return $line;
    }

    /**
     * @param array<string,mixed> $item
     * @param array<string,array<string,mixed>> $types
     */
    private static function jazzLine(array $item, array $types): string
    {
        $type = is_string($item['jazz']) ? ($types[$item['jazz']] ?? null) : null;
        $root = null;
        foreach ($type['roots'] ?? [] as $r) {
            if (is_array($r) && ($r['slug'] ?? null) === ($item['root'] ?? false)) {
                $root = $r;
            }
        }
        if ($type === null || $root === null || !is_bool($item['arpeggio'] ?? null)) {
            throw new HttpException(422, 'That set could not be read. Make a new set and try again.');
        }

        $line = $root['name'] . ' ' . $type['label'] . ' (jazz scale), one octave, mixed articulation';
        if ($item['arpeggio'] && is_array($type['chord'] ?? null)) {
            $line .= ', with the ' . $root['name'] . ' ' . $type['chord']['label'] . ' arpeggio';
        }

        return $line;
    }

    public function system(): string
    {
        return <<<'TXT'
You compose technical etudes for intermediate-to-advanced brass players (trombone, euphonium, trumpet). An etude
is a short, musical study that drills specific scales, arpeggios and articulations while still sounding like a
piece of music: clear phrases, a sense of direction, breathing places, a convincing ending.

Reply with exactly one MusicXML 4.0 score-partwise document and nothing else: no explanation, no Markdown
fences, no DOCTYPE. Keep the MusicXML minimal so it is short; it is re-engraved by software, so beams, stems,
layout, fonts and print elements must be left out.

Rules for the MusicXML:
- One part (id "P1"), one voice, one note at a time. No chords, no <backup>, no <forward>, no grace notes,
  no tuplets.
- Bass clef (F on line 4), written for tenor trombone at concert pitch. Every note between E2 and C5, mostly
  between G2 and B-flat 4.
- Time signature 4/4 throughout. <divisions>4</divisions>, so a sixteenth note has duration 1, an eighth 2,
  a quarter 4, a dotted quarter 6, a half 8, a whole 16. Use only these (dotted eighths 3 and dotted halves 12
  are fine too). Every measure must add up to exactly 16.
- A note is <note><pitch><step>..</step><alter>..</alter><octave>..</octave></pitch><duration>..</duration></note>
  (leave out <alter> for naturals). A rest is <note><rest/><duration>..</duration></note>. Leave out <type>,
  <voice>, <stem>, <beam> and <accidental>: they are added later. The pitch must be the sounding note: write
  alter -1 for every flat and 1 for every sharp, whether or not it is in the key signature.
- Key signatures: <attributes><key><fifths>..</fifths></key></attributes> at the start of the first measure, and
  again at the start of the measure where a section in a new key begins.
- Articulation is shown with slurs: <notations><slur type="start"/></notations> on the first note of a slurred
  group and <notations><slur type="stop"/></notations> on its last. Notes outside a slur are tongued. Slurs
  never overlap. You may also use <notations><articulations><staccato/></articulations></notations>, accent and
  tenuto, sparingly.
- Mark the start of each section with <direction placement="above"><direction-type><words>LABEL</words>
  </direction-type></direction> just before its first note, where LABEL names the scale and articulation
  (for example "B♭ major, 2 slurred, 2 tongued"). You may add dynamics (<dynamics><mf/></dynamics>, pp to ff).

The music:
- Take the sections in the order given, each about 4 to 8 measures, and join them smoothly (a rest to breathe,
  or a short linking figure). The whole etude is at most 64 measures.
- How freely to treat the scales and arpeggios is set by the variation level in the request: follow it exactly.
  At every level, each section uses all the notes of its scale and its arpeggio.
- Apply the section's articulation pattern to its running notes, repeating the pattern in groups:
  "All slurred" = long slurs over whole phrases; "All tongued" = no slurs; "2 slurred, 2 tongued" = in each
  group of 4 notes, slur the first two and tongue the other two; "2 tongued, 2 slurred" = tongue two, slur two;
  "2 slurred, 2 slurred" = slur each pair; "3 slurred, 1 tongued" = slur three, tongue one; "1 tongued, 3
  slurred" = tongue one, slur three; "1 tongued, 2 slurred, 1 tongued" = tongue, slur two, tongue.
  "Mixed articulation" means your own musical choice.
- End on the tonic of the last section with a long note.
TXT;
    }

    public function user(): string
    {
        $lines = [];
        foreach ($this->sections as $i => $section) {
            $lines[] = ($i + 1) . '. ' . $section;
        }

        return "Write one etude with these sections, in this order:\n" . implode("\n", $lines)
            . "\n\n" . self::VARIATION[$this->variation];
    }
}
