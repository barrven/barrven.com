<?php

declare(strict_types=1);

namespace Modules\Quiz;

use Modules\Quiz\Llm\Client;

/**
 * Turns a lesson plus the questions already asked into one new multiple-choice
 * question, either from an LLM provider (see Llm\Factory) or, when
 * QUIZ_MODE=test, from a canned file.
 */
final class QuizGenerator
{
    public const MAX_HISTORY = 200;
    public const MAX_HISTORY_CHARS = 500;

    public function __construct(
        private readonly Courses $courses,
        private readonly ?Client $llm,
        private readonly bool $testMode,
        private readonly string $dataDir = __DIR__ . '/data',
    ) {
    }

    /**
     * @param list<mixed> $history question texts already shown this session
     * @return array{0:int,1:array<string,mixed>} [HTTP status, JSON body]
     */
    public function generate(string $course, string $detail, array $history): array
    {
        $lesson = $this->courses->lesson($course, $detail);
        if ($lesson === null) {
            return [404, ['error' => 'Unknown course or lesson.']];
        }

        if ($this->testMode) {
            $canned = json_decode((string) file_get_contents($this->dataDir . '/exampleRes.json'), true);
            return is_array($canned) ? [200, $canned] : [500, ['error' => 'Test response is unreadable.']];
        }

        if ($this->llm === null) {
            return [500, ['error' => 'The quiz generator is not configured (set QUIZ_API_KEY).']];
        }

        $schema = json_decode((string) file_get_contents($this->dataDir . '/responseSchema.json'), true);
        [$system, $user] = $this->messages($lesson, $history);
        $response = $this->llm->generateJson($system['content'], $user['content'], is_array($schema) ? $schema : []);
        if (isset($response['error'])) {
            return [502, ['error' => $response['error']]];
        }

        $question = $response['data'];
        if (!self::isValidQuestion($question)) {
            return [502, ['error' => 'The model returned an invalid question.']];
        }
        return [200, $question];
    }

    /**
     * Chat messages for a lesson: system prompt + lesson context, then a user
     * message that is either "Begin!" or the do-not-repeat history.
     *
     * @param array{course:string,section:string,detail:string,file:string} $lesson
     * @param list<mixed> $history
     * @return list<array{role:string,content:string}>
     */
    public function messages(array $lesson, array $history): array
    {
        $system = (string) file_get_contents($this->dataDir . '/quizPrompt.txt');
        $system .= "\n<course>{$lesson['course']}</course>\n";
        $system .= "<section>{$lesson['section']}</section>\n";
        $system .= "<detail>{$lesson['detail']}</detail>\n";
        $system .= '<transcript>' . self::utf8((string) file_get_contents($lesson['file'])) . '</transcript>';

        $history = self::cleanHistory($history);
        if ($history === []) {
            $user = 'Begin!';
        } else {
            $user = 'Here is a history of the questions you have asked so far:<history>';
            foreach ($history as $question) {
                $user .= '<q>' . $question . '</q>';
            }
            $user .= '</history>Do not repeat any of the questions listed in the history. Please ask a new question.';
        }

        return [
            ['role' => 'system', 'content' => $system],
            ['role' => 'user', 'content' => $user],
        ];
    }

    /**
     * Keep only string entries, trim them, cap the count (most recent kept) and length.
     *
     * @param list<mixed> $history
     * @return list<string>
     */
    public static function cleanHistory(array $history): array
    {
        $clean = [];
        foreach ($history as $item) {
            if (is_string($item) && trim($item) !== '') {
                $clean[] = mb_substr(trim($item), 0, self::MAX_HISTORY_CHARS);
            }
        }
        return array_slice($clean, -self::MAX_HISTORY);
    }

    /** Some transcripts are Windows-1252 (curly quotes, dashes); json_encode rejects those bytes. */
    private static function utf8(string $text): string
    {
        return mb_check_encoding($text, 'UTF-8') ? $text : mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
    }

    /** True if $q has the fields the front end renders (see responseSchema.json). */
    public static function isValidQuestion(mixed $q): bool
    {
        if (!is_array($q) || !is_string($q['questionText'] ?? null) || !is_string($q['answerExplanationText'] ?? null)) {
            return false;
        }
        if (!is_numeric($q['correct_answer'] ?? null) || !is_array($q['options'] ?? null) || $q['options'] === []) {
            return false;
        }
        $ids = [];
        foreach ($q['options'] as $option) {
            if (!is_array($option) || !isset($option['id']) || !is_numeric($option['id']) || !is_string($option['optionText'] ?? null)) {
                return false;
            }
            $ids[] = (float) $option['id'];
        }
        return in_array((float) $q['correct_answer'], $ids, true);
    }
}
