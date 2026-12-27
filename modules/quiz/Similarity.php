<?php

declare(strict_types=1);

namespace Modules\Quiz;

/**
 * How alike two questions are by their words alone: no model, no network.
 * Used the moment a question is saved, and to pick which older questions the
 * model compares it with (QuestionLinker, decisions.md D27).
 *
 * The question's wording and its right answer are compared separately, because
 * "the default port for HTTP" and "the default port for HTTPS" share nearly
 * every word and only the answer tells them apart.
 */
final class Similarity
{
    /** Scores at or above these make a link of that kind. */
    public const SAME = 0.8;
    public const RELATED = 0.4;
    /** Two questions with different answers are never "same", however alike their wording. */
    private const SAME_MIN_ANSWER = 0.6;

    /** Words that say nothing about the subject, including quiz phrasing. "not" is kept: it reverses a question. */
    private const STOP = [
        'a', 'an', 'the', 'of', 'to', 'in', 'on', 'at', 'for', 'by', 'with', 'from', 'as', 'and', 'or', 'is', 'are', 'was', 'were',
        'be', 'been', 'do', 'does', 'did', 'has', 'have', 'had', 'it', 'its', 'this', 'that', 'these', 'those', 'what', 'which',
        'who', 'when', 'where', 'why', 'how', 'would', 'should', 'can', 'could', 'will', 'you', 'your', 'following', 'best',
        'describe', 'describes', 'statement', 'true', 'primary', 'main', 'purpose', 'correct', 'typically', 'commonly', 'usually',
    ];

    /**
     * @param array{text:string,answer:string} $a
     * @param array{text:string,answer:string} $b
     * @return array{score:float,kind:?string} kind is 'same', 'related' or null
     */
    public static function compare(array $a, array $b): array
    {
        $answer = self::cosine(self::terms($a['answer']), self::terms($b['answer']));
        $score = round(0.6 * self::cosine(self::terms($a['text']), self::terms($b['text'])) + 0.4 * $answer, 3);

        return ['score' => $score, 'kind' => match (true) {
            $score >= self::SAME && $answer >= self::SAME_MIN_ANSWER => 'same',
            $score >= self::RELATED => 'related',
            default => null,
        }];
    }

    /**
     * The meaningful words of a text, lower-cased with common endings removed.
     * A text made only of stop words ("Which of these is it?") keeps them all.
     *
     * @return list<string> unique
     */
    public static function terms(string $text): array
    {
        preg_match_all('/[\p{L}\p{N}]+/u', mb_strtolower($text), $m);
        $words = array_values(array_unique($m[0]));
        $kept = array_values(array_diff($words, self::STOP));

        return array_values(array_unique(array_map(self::stem(...), $kept === [] ? $words : $kept)));
    }

    private static function stem(string $word): string
    {
        if (preg_match('/^\p{L}{5,}$/u', $word) !== 1) {
            return $word;   // short words and anything with a digit (ddr5, 802) stay whole
        }
        $stem = (string) preg_replace(['/ies$/u', '/(?:ing|ed|es|(?<!s)s)$/u'], ['y', ''], $word);

        return mb_strlen($stem) >= 3 ? rtrim($stem, 'e') : $word;
    }

    /**
     * @param list<string> $a
     * @param list<string> $b
     */
    private static function cosine(array $a, array $b): float
    {
        return $a === [] || $b === [] ? 0.0 : count(array_intersect($a, $b)) / sqrt(count($a) * count($b));
    }
}
