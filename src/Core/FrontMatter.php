<?php

declare(strict_types=1);

namespace Core;

/**
 * Splits a Markdown file into its metadata header and body.
 *
 *   ---
 *   title: Hello
 *   tags: [php, notes]
 *   draft: true
 *   ---
 *   Body in Markdown...
 *
 * Supports the flat subset of YAML a content file needs: `key: value`
 * with strings (optionally quoted), true/false, integers and [a, b] lists.
 * Anything fancier belongs in a real YAML parser.
 */
final class FrontMatter
{
    /** @return array{meta: array<string, mixed>, body: string} */
    public static function parse(string $raw): array
    {
        $raw = ltrim(str_replace(["\r\n", "\r"], "\n", $raw), "\u{FEFF}");

        if (!preg_match('/\A---[ \t]*\n(.*?)\n---[ \t]*(?:\n|\z)(.*)\z/s', $raw, $m)) {
            return ['meta' => [], 'body' => $raw];
        }

        $meta = [];
        foreach (explode("\n", $m[1]) as $line) {
            if (trim($line) === '' || str_starts_with(ltrim($line), '#')) {
                continue;
            }
            if (preg_match('/^([A-Za-z_][\w-]*)\s*:\s*(.*)$/', $line, $kv)) {
                $meta[strtolower($kv[1])] = self::value(trim($kv[2]));
            }
        }

        return ['meta' => $meta, 'body' => ltrim($m[2], "\n")];
    }

    private static function value(string $v): mixed
    {
        if ($v === '') {
            return '';
        }
        if (preg_match('/^\[(.*)\]$/', $v, $m)) {
            $parts = $m[1] === '' ? [] : array_map(static fn (string $p): mixed => self::value(trim($p)), explode(',', $m[1]));
            return array_values(array_filter($parts, static fn ($p): bool => $p !== ''));
        }
        if (preg_match('/^(["\'])(.*)\1$/', $v, $m)) {
            return $m[2];
        }
        return match (strtolower($v)) {
            'true', 'yes' => true,
            'false', 'no' => false,
            default => preg_match('/^-?\d+$/', $v) ? (int) $v : $v,
        };
    }
}
