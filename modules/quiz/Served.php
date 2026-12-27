<?php

declare(strict_types=1);

namespace Modules\Quiz;

/**
 * Which saved questions this browser session was given, and the random value
 * its ratings and flags are stored under (decisions.md D27). Ids are easy to
 * guess, so rating or commenting on a question needs it to be in this list.
 * Works on an array passed by reference (in production `$_SESSION`), like History.
 */
final class Served
{
    public const SESSION_KEY = 'quiz_served';
    public const VOTER_KEY = 'quiz_voter';
    public const MAX = 500;

    /** @param array<mixed> $session changed in place */
    public static function add(array &$session, int $id): void
    {
        $ids = array_values(array_diff(self::ids($session), [$id]));
        $ids[] = $id;
        $session[self::SESSION_KEY] = array_slice($ids, -self::MAX);
    }

    /** @param array<mixed> $session */
    public static function has(array $session, int $id): bool
    {
        return in_array($id, self::ids($session), true);
    }

    /** @param array<mixed> $session changed in place */
    public static function voter(array &$session): string
    {
        if (!is_string($session[self::VOTER_KEY] ?? null)) {
            $session[self::VOTER_KEY] = bin2hex(random_bytes(16));
        }

        return $session[self::VOTER_KEY];
    }

    /** @return list<int> */
    private static function ids(array $session): array
    {
        $ids = $session[self::SESSION_KEY] ?? null;

        return is_array($ids) ? array_values(array_filter($ids, 'is_int')) : [];
    }
}
