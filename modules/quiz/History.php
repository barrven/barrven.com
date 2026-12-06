<?php

declare(strict_types=1);

namespace Modules\Quiz;

/**
 * Questions already asked, per lesson, kept in the visitor's session so the
 * model can be told not to repeat them (decisions.md D18).
 *
 * The browser used to send this list with every request and it went into the
 * prompt as sent, so anyone could add ~100k characters of their own text to
 * each call. Now only question texts the server itself returned are stored,
 * each capped, so the prompt's history is bounded (at most MAX_PER_LESSON x
 * MAX_CHARS characters) and the visitor can't write into it.
 *
 * Works on an array passed by reference (in production `$_SESSION`), so tests
 * need no session.
 */
final class History
{
    public const SESSION_KEY = 'quiz_history';
    public const MAX_PER_LESSON = 50;
    public const MAX_CHARS = 300;
    /** Lessons remembered per session; the least recently used is dropped first. */
    public const MAX_LESSONS = 10;

    /**
     * Session key for one lesson: "<course slug>/<lesson slug>". Pass slugs from
     * CourseStore::lesson(), never raw input. The "/" means a key is never a
     * numeric string (PHP would turn that into an int key).
     */
    public static function key(string $course, string $lesson): string
    {
        return $course . '/' . $lesson;
    }

    /**
     * Question texts asked for this lesson, oldest first.
     *
     * @param array<mixed> $session
     * @return list<string>
     */
    public static function get(array $session, string $key): array
    {
        $list = $session[self::SESSION_KEY][$key] ?? null;
        if (!is_array($list)) {
            return [];
        }

        return array_values(array_filter($list, 'is_string'));
    }

    /**
     * The stored text of a question that was asked for this lesson, matched the
     * way add() stores it (trimmed, capped), or null if it wasn't asked in this
     * session. Lets the server trust a question text sent back by the browser.
     *
     * @param array<mixed> $session
     */
    public static function find(array $session, string $key, string $question): ?string
    {
        $question = mb_substr(trim($question), 0, self::MAX_CHARS);

        return $question !== '' && in_array($question, self::get($session, $key), true) ? $question : null;
    }

    /**
     * Record a question returned for this lesson. Blank text is ignored; a
     * repeat moves to the end instead of being stored twice.
     *
     * @param array<mixed> $session changed in place
     */
    public static function add(array &$session, string $key, string $question): void
    {
        $question = mb_substr(trim($question), 0, self::MAX_CHARS);
        if ($question === '') {
            return;
        }

        $lessons = is_array($session[self::SESSION_KEY] ?? null) ? $session[self::SESSION_KEY] : [];

        $list = array_values(array_filter(
            self::get($session, $key),
            static fn (string $asked): bool => $asked !== $question,
        ));
        $list[] = $question;

        // Re-insert at the end so the order of keys is least to most recently used.
        unset($lessons[$key]);
        $lessons[$key] = array_slice($list, -self::MAX_PER_LESSON);

        $session[self::SESSION_KEY] = array_slice($lessons, -self::MAX_LESSONS, null, true);
    }
}
