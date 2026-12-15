<?php

declare(strict_types=1);

namespace Modules\Randomizer;

use DOMDocument;
use DOMElement;

/**
 * Turns the MusicXML an LLM wrote into MusicXML that is safe and sound to render and play.
 *
 * Nothing from the model's document is passed through. It is parsed (no network, no DTD, no entities) and only
 * the music is read from it, as a flat line of single notes and rests with their slurs, ties, articulations,
 * key changes, dynamics and short text labels. A fresh score is then written from that line by this class:
 *   - in 4/4, re-barred here, so a model that miscounts a bar still gives whole bars (a note that crosses a
 *     barline is split and tied, and the last bar is filled with rests);
 *   - durations rounded to sixteenth notes and written as plain or dotted values;
 *   - accidentals worked out from the key signature, slurs balanced, ties only between equal pitches;
 *   - for the treble clef (B-flat trumpet), the same written notes moved by whole octaves into the trumpet's
 *     range, as bin/make-treble.php does for the stored files.
 * Anything it can't read is an EtudeException with a message that is safe to show.
 */
final class EtudeXml
{
    public const MAX_INPUT = 400000;      // bytes of model output read at all
    public const MAX_NOTES = 1500;
    public const MAX_BARS = 80;
    public const MIN_NOTES = 8;
    private const BAR = 16;               // sixteenths in a 4/4 bar
    private const DIVISIONS = 4;          // per quarter note, in the output
    private const LOWEST = 28;            // MIDI E1 and C6: anything outside is not a brass etude
    private const HIGHEST = 84;
    private const TRUMPET_LOW = 54;       // written F#3 to C6, as in bin/make-treble.php
    private const TRUMPET_HIGH = 84;

    private const STEPS = ['C' => 0, 'D' => 2, 'E' => 4, 'F' => 5, 'G' => 7, 'A' => 9, 'B' => 11];
    private const ACCIDENTALS = [2 => 'double-sharp', 1 => 'sharp', 0 => 'natural', -1 => 'flat', -2 => 'flat-flat'];
    private const ARTICULATIONS = ['staccato', 'staccatissimo', 'accent', 'strong-accent', 'tenuto'];
    private const DYNAMICS = ['pp', 'p', 'mp', 'mf', 'f', 'ff'];
    /** Written lengths in sixteenths: [type, dotted] */
    private const LENGTHS = [16 => ['whole', false], 12 => ['half', true], 8 => ['half', false], 6 => ['quarter', true],
        4 => ['quarter', false], 3 => ['eighth', true], 2 => ['eighth', false], 1 => ['16th', false]];
    private const SHARP_ORDER = ['F', 'C', 'G', 'D', 'A', 'E', 'B'];

    /**
     * The notes of the model's reply.
     *
     * @return list<array<string,mixed>> events: ['rest' => bool, 'step', 'alter', 'octave', 'len' (sixteenths),
     *         'slurStart', 'slurStop', 'tieStart', 'tieStop' (bools), 'arts' (list), 'words' (?string),
     *         'dynamic' (?string), 'key' (?int)]
     * @throws EtudeException
     */
    public static function read(string $reply): array
    {
        $reply = substr($reply, 0, self::MAX_INPUT);
        $start = strpos($reply, '<score-partwise');
        $end = strrpos($reply, '</score-partwise>');
        if ($start === false || $end === false || $end < $start) {
            throw new EtudeException('The etude did not come back as MusicXML.');
        }
        $xml = substr($reply, $start, $end - $start + strlen('</score-partwise>'));
        // No DOCTYPE, entity or CDATA can appear inside the root element: anything starting "<!" but a comment is refused
        if (preg_match('/<!(?!--)/', $xml) === 1) {
            throw new EtudeException('The etude was not plain MusicXML.');
        }

        $doc = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $ok = $doc->loadXML('<?xml version="1.0" encoding="UTF-8"?>' . $xml, LIBXML_NONET | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$ok || $doc->documentElement === null || $doc->documentElement->tagName !== 'score-partwise') {
            throw new EtudeException('The etude\'s MusicXML could not be read.');
        }

        $part = self::child($doc->documentElement, 'part');
        if ($part === null) {
            throw new EtudeException('The etude had no music in it.');
        }

        $events = [];
        $divisions = 1;
        $pending = ['words' => null, 'dynamic' => null, 'key' => null];
        $notes = 0;
        foreach (self::children($part, 'measure') as $measure) {
            foreach ($measure->childNodes as $node) {
                if (!$node instanceof DOMElement) {
                    continue;
                }
                if ($node->tagName === 'attributes') {
                    $d = self::child($node, 'divisions');
                    if ($d !== null) {
                        $value = (int) trim($d->textContent);
                        if ($value < 1 || $value > 960) {
                            throw new EtudeException('The etude\'s rhythm could not be read.');
                        }
                        $divisions = $value;
                    }
                    $fifths = self::child(self::child($node, 'key'), 'fifths');
                    if ($fifths !== null && preg_match('/^\s*-?\d\s*$/', $fifths->textContent) === 1) {
                        $pending['key'] = max(-7, min(7, (int) trim($fifths->textContent)));
                    }
                } elseif ($node->tagName === 'direction') {
                    foreach ($node->getElementsByTagName('words') as $words) {
                        $text = self::cleanText($words->textContent);
                        if ($text !== '') {
                            $pending['words'] = $pending['words'] === null ? $text : mb_substr($pending['words'] . ' ' . $text, 0, 80);
                        }
                    }
                    foreach ($node->getElementsByTagName('dynamics') as $dynamics) {
                        foreach ($dynamics->childNodes as $mark) {
                            if ($mark instanceof DOMElement && in_array($mark->tagName, self::DYNAMICS, true)) {
                                $pending['dynamic'] = $mark->tagName;
                            }
                        }
                    }
                } elseif ($node->tagName === 'note') {
                    $event = self::readNote($node, $divisions);
                    if ($event === null) {
                        continue;
                    }
                    if (++$notes > self::MAX_NOTES) {
                        throw new EtudeException('The etude was too long.');
                    }
                    $events[] = $event + $pending;
                    $pending = ['words' => null, 'dynamic' => null, 'key' => null];
                }
            }
        }

        $pitched = count(array_filter($events, static fn (array $e): bool => !$e['rest']));
        if ($pitched < self::MIN_NOTES) {
            throw new EtudeException('The etude had too few notes.');
        }
        if (array_sum(array_column($events, 'len')) > self::MAX_BARS * self::BAR) {
            throw new EtudeException('The etude was too long.');
        }

        return $events;
    }

    /**
     * A new MusicXML document for the events.
     *
     * @param list<array<string,mixed>> $events from read()
     */
    public static function write(array $events, string $title, bool $treble): string
    {
        if ($treble) {
            $events = self::toTrumpet($events);
        }
        $bars = self::rebar($events);

        $doc = new DOMDocument('1.0', 'UTF-8');
        $score = $doc->appendChild($doc->createElement('score-partwise'));
        $score->setAttribute('version', '4.0');
        $work = $score->appendChild($doc->createElement('work'));
        self::add($doc, $work, 'work-title', $title);
        $partList = $score->appendChild($doc->createElement('part-list'));
        $scorePart = $partList->appendChild($doc->createElement('score-part'));
        $scorePart->setAttribute('id', 'P1');
        self::add($doc, $scorePart, 'part-name', $treble ? 'Trumpet in B♭' : 'Bass');
        $part = $score->appendChild($doc->createElement('part'));
        $part->setAttribute('id', 'P1');

        $fifths = 0;
        foreach ($bars as $index => $bar) {
            $measure = $part->appendChild($doc->createElement('measure'));
            $measure->setAttribute('number', (string) ($index + 1));
            $keyChange = null;
            foreach ($bar as $event) {
                if ($event['key'] !== null) {
                    $keyChange = $event['key'];
                }
            }
            if ($index === 0 || ($keyChange !== null && $keyChange !== $fifths)) {
                $fifths = $keyChange ?? $fifths;
                $attributes = $measure->appendChild($doc->createElement('attributes'));
                if ($index === 0) {
                    self::add($doc, $attributes, 'divisions', (string) self::DIVISIONS);
                }
                $key = $attributes->appendChild($doc->createElement('key'));
                self::add($doc, $key, 'fifths', (string) $fifths);
                if ($index === 0) {
                    $time = $attributes->appendChild($doc->createElement('time'));
                    self::add($doc, $time, 'beats', '4');
                    self::add($doc, $time, 'beat-type', '4');
                    $clef = $attributes->appendChild($doc->createElement('clef'));
                    self::add($doc, $clef, 'sign', $treble ? 'G' : 'F');
                    self::add($doc, $clef, 'line', $treble ? '2' : '4');
                }
            }

            $state = self::keyState($fifths);
            foreach ($bar as $event) {
                if ($event['words'] !== null || $event['dynamic'] !== null) {
                    $direction = $measure->appendChild($doc->createElement('direction'));
                    $direction->setAttribute('placement', $event['words'] !== null ? 'above' : 'below');
                    if ($event['words'] !== null) {
                        $type = $direction->appendChild($doc->createElement('direction-type'));
                        $words = self::add($doc, $type, 'words', $event['words']);
                        $words->setAttribute('font-weight', 'bold');
                    }
                    if ($event['dynamic'] !== null) {
                        $type = $direction->appendChild($doc->createElement('direction-type'));
                        $dynamics = $type->appendChild($doc->createElement('dynamics'));
                        $dynamics->appendChild($doc->createElement($event['dynamic']));
                    }
                }
                $measure->appendChild(self::noteElement($doc, $event, $state));
            }
            if ($index === count($bars) - 1) {
                $barline = $measure->appendChild($doc->createElement('barline'));
                $barline->setAttribute('location', 'right');
                self::add($doc, $barline, 'bar-style', 'light-heavy');
            }
        }

        $doc->formatOutput = false;

        return (string) $doc->saveXML();
    }

    /** @return array<string,mixed>|null */
    private static function readNote(DOMElement $note, int $divisions): ?array
    {
        // One line of single notes: chords, grace and cue notes are left out
        if (self::child($note, 'chord') !== null || self::child($note, 'grace') !== null || self::child($note, 'cue') !== null) {
            return null;
        }
        $duration = self::child($note, 'duration');
        $raw = $duration === null ? 0.0 : (float) trim($duration->textContent);
        $len = (int) round($raw * 4 / $divisions);
        if ($raw <= 0 || $len < 1) {
            return null;
        }

        $event = ['rest' => true, 'step' => '', 'alter' => 0, 'octave' => 0, 'len' => $len,
            'slurStart' => false, 'slurStop' => false, 'tieStart' => false, 'tieStop' => false, 'arts' => []];

        $pitch = self::child($note, 'pitch');
        if ($pitch !== null) {
            $step = strtoupper(trim((string) self::child($pitch, 'step')?->textContent));
            $alterText = trim((string) self::child($pitch, 'alter')?->textContent);
            $octaveText = trim((string) self::child($pitch, 'octave')?->textContent);
            if (!isset(self::STEPS[$step]) || preg_match('/^-?\d$/', $octaveText) !== 1
                || ($alterText !== '' && preg_match('/^-?[0-2](\.0+)?$/', $alterText) !== 1)) {
                throw new EtudeException('The etude had a note that could not be read.');
            }
            $event['rest'] = false;
            $event['step'] = $step;
            $event['alter'] = (int) $alterText;
            $event['octave'] = (int) $octaveText;
            $midi = self::midi($event);
            if ($midi < self::LOWEST || $midi > self::HIGHEST) {
                throw new EtudeException('The etude went outside the instrument\'s range.');
            }
        } elseif (self::child($note, 'rest') === null) {
            return null;   // unpitched or unknown
        }

        foreach (self::children($note, 'tie') as $tie) {
            $event[$tie->getAttribute('type') === 'start' ? 'tieStart' : 'tieStop'] = true;
        }
        foreach (self::children($note, 'notations') as $notations) {
            foreach ($notations->childNodes as $mark) {
                if (!$mark instanceof DOMElement) {
                    continue;
                }
                if ($mark->tagName === 'slur') {
                    $type = $mark->getAttribute('type');
                    if ($type === 'start') {
                        $event['slurStart'] = true;
                    } elseif ($type === 'stop') {
                        $event['slurStop'] = true;
                    }
                } elseif ($mark->tagName === 'tied') {
                    $event[$mark->getAttribute('type') === 'start' ? 'tieStart' : 'tieStop'] = true;
                } elseif ($mark->tagName === 'articulations') {
                    foreach ($mark->childNodes as $art) {
                        if ($art instanceof DOMElement && in_array($art->tagName, self::ARTICULATIONS, true)
                            && !in_array($art->tagName, $event['arts'], true)) {
                            $event['arts'][] = $art->tagName;
                        }
                    }
                }
            }
        }
        if ($event['rest']) {
            $event['slurStart'] = $event['slurStop'] = $event['tieStart'] = $event['tieStop'] = false;
            $event['arts'] = [];
        }

        return $event;
    }

    /**
     * Whole 4/4 bars. A note that doesn't fit what is left of a bar is split there and tied; every piece is a
     * plain or dotted length. Slurs are balanced and ties are kept only between equal pitches.
     *
     * @param list<array<string,mixed>> $events
     * @return list<list<array<string,mixed>>>
     */
    private static function rebar(array $events): array
    {
        $events = self::tidy($events);
        $bars = [[]];
        $at = 0;
        $carryKey = null;
        foreach ($events as $event) {
            $left = $event['len'];
            $first = true;
            while ($left > 0) {
                if ($at === self::BAR) {
                    $bars[] = [];
                    $at = 0;
                }
                $room = self::BAR - $at;
                $chunk = min($left, $room);
                foreach (self::pieces($chunk) as $i => $len) {
                    $last = $left - $len === 0;
                    $piece = $event;
                    $piece['len'] = $len;
                    $piece['tieStop'] = $first ? $event['tieStop'] : !$event['rest'];
                    $piece['tieStart'] = $last ? $event['tieStart'] : !$event['rest'];
                    $piece['slurStart'] = $first && $event['slurStart'];
                    $piece['slurStop'] = $last && $event['slurStop'];
                    if (!$first) {
                        $piece['arts'] = [];
                        $piece['words'] = null;
                        $piece['dynamic'] = null;
                        $piece['key'] = null;
                    }
                    // A key change takes effect at the start of a bar, the next one if it falls inside a bar
                    if ($piece['key'] !== null && $at !== 0) {
                        $carryKey = $piece['key'];
                        $piece['key'] = null;
                    } elseif ($at === 0 && $carryKey !== null && $piece['key'] === null) {
                        $piece['key'] = $carryKey;
                    }
                    if ($at === 0) {
                        $carryKey = null;
                    }
                    $bars[count($bars) - 1][] = $piece;
                    $at += $len;
                    $left -= $len;
                    $first = false;
                }
            }
        }
        if ($at < self::BAR) {
            foreach (self::pieces(self::BAR - $at) as $len) {
                $bars[count($bars) - 1][] = ['rest' => true, 'step' => '', 'alter' => 0, 'octave' => 0, 'len' => $len,
                    'slurStart' => false, 'slurStop' => false, 'tieStart' => false, 'tieStop' => false, 'arts' => [],
                    'words' => null, 'dynamic' => null, 'key' => null];
            }
        }

        return $bars;
    }

    /**
     * @param list<array<string,mixed>> $events
     * @return list<array<string,mixed>>
     */
    private static function tidy(array $events): array
    {
        $count = count($events);
        // Ties: only from a note to the very next one at the same pitch
        for ($i = 0; $i < $count; $i++) {
            $next = $events[$i + 1] ?? null;
            $same = $next !== null && !$events[$i]['rest'] && !$next['rest'] && self::midi($events[$i]) === self::midi($next);
            if ($events[$i]['tieStart'] && !($same && $next['tieStop'])) {
                $events[$i]['tieStart'] = false;
            }
        }
        for ($i = 0; $i < $count; $i++) {
            if ($events[$i]['tieStop'] && !($i > 0 && $events[$i - 1]['tieStart'])) {
                $events[$i]['tieStop'] = false;
            }
        }
        // Slurs: one level, opened on a note and closed on a later one
        $open = null;
        for ($i = 0; $i < $count; $i++) {
            $e = &$events[$i];
            if ($e['rest']) {
                continue;
            }
            if ($e['slurStart'] && $e['slurStop']) {
                $e['slurStart'] = $e['slurStop'] = false;
            }
            if ($e['slurStart']) {
                if ($open !== null) {
                    $e['slurStart'] = false;   // already inside a slur: carry on
                } else {
                    $open = $i;
                }
            } elseif ($e['slurStop']) {
                if ($open === null) {
                    $e['slurStop'] = false;
                } else {
                    $open = null;
                }
            }
            unset($e);
        }
        if ($open !== null) {
            for ($i = $count - 1; $i > $open; $i--) {
                if (!$events[$i]['rest']) {
                    $events[$i]['slurStop'] = true;
                    $open = null;
                    break;
                }
            }
            if ($open !== null) {
                $events[$open]['slurStart'] = false;
            }
        }

        return $events;
    }

    /** @return list<int> a length in sixteenths as plain or dotted values, longest first */
    private static function pieces(int $len): array
    {
        $out = [];
        while ($len > 0) {
            foreach (array_keys(self::LENGTHS) as $size) {
                if ($size <= $len) {
                    $out[] = $size;
                    $len -= $size;
                    break;
                }
            }
        }

        return $out;
    }

    /**
     * The same written notes, moved by whole octaves to sit in the trumpet's written range as well as they can.
     *
     * @param list<array<string,mixed>> $events
     * @return list<array<string,mixed>>
     */
    private static function toTrumpet(array $events): array
    {
        $midis = array_map(self::midi(...), array_values(array_filter($events, static fn (array $e): bool => !$e['rest'])));
        $best = 1;
        $bestMiss = PHP_INT_MAX;
        foreach ([1, 2, 0] as $octaves) {
            $miss = 0;
            foreach ($midis as $m) {
                $m += 12 * $octaves;
                $miss += $m < self::TRUMPET_LOW ? self::TRUMPET_LOW - $m : ($m > self::TRUMPET_HIGH ? $m - self::TRUMPET_HIGH : 0);
            }
            if ($miss < $bestMiss) {
                $best = $octaves;
                $bestMiss = $miss;
            }
        }

        return array_map(static function (array $e) use ($best): array {
            if (!$e['rest']) {
                $e['octave'] += $best;
            }

            return $e;
        }, $events);
    }

    /** @param array<string,int> $state the alteration in force for each "<step><octave>" (and each step from the key) */
    private static function noteElement(DOMDocument $doc, array $event, array &$state): DOMElement
    {
        $note = $doc->createElement('note');
        if ($event['rest']) {
            $note->appendChild($doc->createElement('rest'));
        } else {
            $pitch = $note->appendChild($doc->createElement('pitch'));
            self::add($doc, $pitch, 'step', $event['step']);
            if ($event['alter'] !== 0) {
                self::add($doc, $pitch, 'alter', (string) $event['alter']);
            }
            self::add($doc, $pitch, 'octave', (string) $event['octave']);
        }
        self::add($doc, $note, 'duration', (string) ($event['len'] * self::DIVISIONS / 4));
        if ($event['tieStop']) {
            $note->appendChild($doc->createElement('tie'))->setAttribute('type', 'stop');
        }
        if ($event['tieStart']) {
            $note->appendChild($doc->createElement('tie'))->setAttribute('type', 'start');
        }
        self::add($doc, $note, 'voice', '1');
        [$type, $dotted] = self::LENGTHS[$event['len']];
        self::add($doc, $note, 'type', $type);
        if ($dotted) {
            $note->appendChild($doc->createElement('dot'));
        }

        if (!$event['rest']) {
            $slot = $event['step'] . $event['octave'];
            $current = $state[$slot] ?? $state[$event['step']];
            if ($current !== $event['alter']) {
                $state[$slot] = $event['alter'];
                // A tied-over note keeps the accidental of the note it continues, so it isn't written again
                if (!$event['tieStop']) {
                    self::add($doc, $note, 'accidental', self::ACCIDENTALS[$event['alter']]);
                }
            }
        }

        $marks = [];
        if ($event['tieStop']) {
            $marks[] = ['tied', 'stop'];
        }
        if ($event['tieStart']) {
            $marks[] = ['tied', 'start'];
        }
        if ($event['slurStop']) {
            $marks[] = ['slur', 'stop'];
        }
        if ($event['slurStart']) {
            $marks[] = ['slur', 'start'];
        }
        if ($marks !== [] || $event['arts'] !== []) {
            $notations = $note->appendChild($doc->createElement('notations'));
            foreach ($marks as [$name, $type]) {
                $mark = $notations->appendChild($doc->createElement($name));
                $mark->setAttribute('type', $type);
                if ($name === 'slur') {
                    $mark->setAttribute('number', '1');
                }
            }
            if ($event['arts'] !== []) {
                $articulations = $notations->appendChild($doc->createElement('articulations'));
                foreach ($event['arts'] as $art) {
                    $articulations->appendChild($doc->createElement($art));
                }
            }
        }

        return $note;
    }

    /** @return array<string,int> the alteration of each step under a key signature */
    private static function keyState(int $fifths): array
    {
        $state = array_fill_keys(array_keys(self::STEPS), 0);
        $order = $fifths >= 0 ? self::SHARP_ORDER : array_reverse(self::SHARP_ORDER);
        for ($i = 0; $i < abs($fifths); $i++) {
            $state[$order[$i]] = $fifths > 0 ? 1 : -1;
        }

        return $state;
    }

    /** @param array<string,mixed> $e */
    private static function midi(array $e): int
    {
        return self::STEPS[$e['step']] + $e['alter'] + 12 * ($e['octave'] + 1);
    }

    private static function cleanText(string $text): string
    {
        $text = preg_replace('/[\p{C}]+/u', ' ', $text) ?? '';

        return mb_substr(trim(preg_replace('/\s+/u', ' ', $text) ?? ''), 0, 80);
    }

    private static function add(DOMDocument $doc, \DOMNode $parent, string $name, string $text): DOMElement
    {
        $element = $doc->createElement($name);
        $element->appendChild($doc->createTextNode($text));
        $parent->appendChild($element);

        return $element;
    }

    private static function child(?DOMElement $parent, string $name): ?DOMElement
    {
        if ($parent === null) {
            return null;
        }
        foreach ($parent->childNodes as $node) {
            if ($node instanceof DOMElement && $node->tagName === $name) {
                return $node;
            }
        }

        return null;
    }

    /** @return list<DOMElement> */
    private static function children(DOMElement $parent, string $name): array
    {
        $out = [];
        foreach ($parent->childNodes as $node) {
            if ($node instanceof DOMElement && $node->tagName === $name) {
                $out[] = $node;
            }
        }

        return $out;
    }
}
