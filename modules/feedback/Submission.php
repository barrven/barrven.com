<?php

declare(strict_types=1);

namespace Modules\Feedback;

use Core\HttpException;

/**
 * Validates and normalises the JSON "payload" of POST /api/feedback.
 * Unknown fields are ignored (so newer clients can talk to this server);
 * every known field is trimmed, typed and length-capped.
 */
final class Submission
{
    public const SCHEMA_VERSION = 1;
    public const TYPES = ['bug', 'idea', 'question', 'praise', 'other'];
    public const CLIENTS = ['native', 'web'];

    public const MAX_MODULES = 50;
    public const MAX_CUSTOM = 20;

    /** field => max characters */
    private const TEXT = [
        'summary' => 200,
        'message' => 10000,
        'steps' => 5000,
        'expected' => 2000,
        'actual' => 2000,
        'app_build' => 100,
        'platform' => 100,
        'os' => 200,
        'locale' => 35,
        'active_screen' => 200,
    ];

    /**
     * @param mixed $payload decoded JSON
     * @return array<string, mixed> ready for Store::add()
     * @throws HttpException 422 with a message naming the bad field
     */
    public static function validate(mixed $payload): array
    {
        if (!is_array($payload) || array_is_list($payload) && $payload !== []) {
            throw new HttpException(422, 'The payload must be a JSON object.');
        }

        $product = self::text($payload, 'product', 100);
        $version = self::text($payload, 'version', 50);
        $message = self::text($payload, 'message', self::TEXT['message']);
        foreach (['product' => $product, 'version' => $version, 'message' => $message] as $field => $value) {
            if ($value === '') {
                throw new HttpException(422, "\"$field\" is required.");
            }
        }
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9 ._+\-]*$/', $product)) {
            throw new HttpException(422, '"product" may only contain letters, digits, spaces and . _ + -');
        }

        $client = self::text($payload, 'client', 10) ?: 'native';
        if (!in_array($client, self::CLIENTS, true)) {
            throw new HttpException(422, '"client" must be one of: ' . implode(', ', self::CLIENTS) . '.');
        }

        $type = strtolower(self::text($payload, 'type', 20) ?: 'other');
        if (!in_array($type, self::TYPES, true)) {
            throw new HttpException(422, '"type" must be one of: ' . implode(', ', self::TYPES) . '.');
        }

        $email = self::text($payload, 'contact_email', 254);
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new HttpException(422, '"contact_email" is not a valid email address.');
        }

        $out = [
            'product' => $product,
            'version' => $version,
            'client' => $client,
            'type' => $type,
            'contact_email' => $email === '' ? null : $email,
            'open_modules' => self::stringList($payload['open_modules'] ?? [], 'open_modules'),
            'custom' => self::stringMap($payload['custom'] ?? [], 'custom'),
            'schema_version' => self::SCHEMA_VERSION,
        ];
        foreach (self::TEXT as $field => $max) {
            $out[$field] = $field === 'message' ? $message : self::text($payload, $field, $max);
        }

        return $out;
    }

    /** A trimmed string field; non-scalars count as missing. Control characters (except newlines/tabs) are dropped. */
    private static function text(array $payload, string $field, int $max): string
    {
        $value = $payload[$field] ?? '';
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            return '';
        }

        return mb_substr(self::clean((string) $value), 0, $max);
    }

    private static function clean(string $value): string
    {
        $value = mb_convert_encoding($value, 'UTF-8', 'UTF-8');

        return trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value));
    }

    /** @return list<string> */
    private static function stringList(mixed $value, string $field): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new HttpException(422, "\"$field\" must be a list of strings.");
        }
        $out = [];
        foreach (array_slice($value, 0, self::MAX_MODULES) as $item) {
            if (is_string($item) && ($item = mb_substr(self::clean($item), 0, 100)) !== '') {
                $out[] = $item;
            }
        }

        return $out;
    }

    /** @return array<string, string> */
    private static function stringMap(mixed $value, string $field): array
    {
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new HttpException(422, "\"$field\" must be an object of short strings.");
        }
        $out = [];
        foreach ($value as $k => $v) {
            if (count($out) >= self::MAX_CUSTOM) {
                break;
            }
            if (!is_scalar($v)) {
                continue;
            }
            $k = mb_substr(self::clean((string) $k), 0, 50);
            if ($k !== '') {
                $out[$k] = mb_substr(self::clean((string) (is_bool($v) ? ($v ? 'true' : 'false') : $v)), 0, 500);
            }
        }

        return $out;
    }
}
