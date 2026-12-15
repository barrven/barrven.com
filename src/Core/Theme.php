<?php

declare(strict_types=1);

namespace Core;

/**
 * Colour themes. Every public/assets/core/themes/<id>.css is a theme: it sets
 * the palette tokens (see the "Theme contract" in core/site.css) under
 * :root[data-theme="<id>"], and starts with a header comment PHP reads:
 *
 *   /* Theme: Warm paper
 *      Scheme: light
 *      Order: 30 *\/
 *
 * Scheme (light|dark) sets the browser's color-scheme and picks the sun or
 * moon icon. Order sorts the picker (lower first). Adding a palette means
 * adding one file; nothing else needs to change.
 *
 * The visitor's choice is the barrven_theme cookie, set by the server
 * (POST /theme) because Safari caps script-set cookies at 7 days. No cookie
 * means "system": follow the device's light/dark setting with SYSTEM_DARK or
 * SYSTEM_LIGHT, resolved before first paint by core/theme.js.
 */
final class Theme
{
    public const COOKIE = 'barrven_theme';
    public const DAYS = 395; // 13 months
    public const SYSTEM = 'system';
    public const SYSTEM_DARK = 'dark';
    public const SYSTEM_LIGHT = 'light';

    /** @var array<string, array{id: string, label: string, scheme: string, order: int, bg: string, accent: string, accent2: string}>|null */
    private static ?array $themes = null;

    /**
     * Every theme, sorted for the picker.
     *
     * @return array<string, array{id: string, label: string, scheme: string, order: int, bg: string, accent: string, accent2: string}>
     */
    public static function all(): array
    {
        if (self::$themes !== null) {
            return self::$themes;
        }

        $themes = [];
        foreach (glob(self::dir() . '/*.css') ?: [] as $file) {
            $id = basename($file, '.css');
            if (preg_match('/^[a-z0-9-]+$/', $id) !== 1) {
                continue;
            }
            $themes[$id] = self::read($id, (string) file_get_contents($file));
        }
        uasort($themes, static fn (array $a, array $b): int => [$a['order'], $a['label']] <=> [$b['order'], $b['label']]);

        return self::$themes = $themes;
    }

    /** The visitor's choice: a theme id, or 'system'. */
    public static function choice(): string
    {
        $value = $_COOKIE[self::COOKIE] ?? null;

        return is_string($value) && isset(self::all()[$value]) ? $value : self::SYSTEM;
    }

    /** Remembers a choice ('system' forgets it). Returns false for an unknown theme. */
    public static function save(string $choice): bool
    {
        if ($choice === self::SYSTEM) {
            self::setCookie('', 1);
            unset($_COOKIE[self::COOKIE]);

            return true;
        }
        if (!isset(self::all()[$choice])) {
            return false;
        }
        self::setCookie($choice, time() + self::DAYS * 86400);
        $_COOKIE[self::COOKIE] = $choice;

        return true;
    }

    /**
     * The theme to render before any script runs. For 'system' this is
     * SYSTEM_DARK; core/theme.js switches to SYSTEM_LIGHT before first paint
     * when the device prefers light.
     */
    public static function initial(): string
    {
        $choice = self::choice();

        return $choice === self::SYSTEM ? self::SYSTEM_DARK : $choice;
    }

    /**
     * Theme stylesheets the page needs up front: the chosen one, or both
     * system themes. The picker loads others when one is chosen.
     *
     * @return list<string> asset paths
     */
    public static function stylesheets(): array
    {
        $ids = self::choice() === self::SYSTEM ? [self::SYSTEM_DARK, self::SYSTEM_LIGHT] : [self::choice()];

        return array_values(array_map(static fn (string $id): string => 'core/themes/' . $id . '.css', array_unique($ids)));
    }

    /** @return array{id: string, label: string, scheme: string, order: int, bg: string, accent: string, accent2: string} */
    private static function read(string $id, string $css): array
    {
        $header = preg_match('~^\s*/\*(.*?)\*/~s', $css, $m) === 1 ? $m[1] : '';
        $field = static fn (string $name): ?string => preg_match('/^\s*' . $name . ':\s*(.+?)\s*$/mi', $header, $f) === 1 ? $f[1] : null;
        $token = static fn (string $name): string => preg_match('/--' . $name . ':\s*(#[0-9a-fA-F]{3,8})\b/', $css, $t) === 1 ? $t[1] : '';

        $scheme = strtolower((string) $field('Scheme'));

        return [
            'id' => $id,
            'label' => $field('Theme') ?? ucfirst(str_replace('-', ' ', $id)),
            'scheme' => $scheme === 'light' ? 'light' : 'dark',
            'order' => (int) ($field('Order') ?? 100),
            // For the picker's swatches and <meta name="theme-color">.
            'bg' => $token('bg'),
            'accent' => $token('accent'),
            'accent2' => $token('accent-2'),
        ];
    }

    private static function dir(): string
    {
        return PUBLIC_ROOT . '/assets/core/themes';
    }

    private static function setCookie(string $value, int $expires): void
    {
        if (headers_sent()) {
            return; // command-line tests
        }
        // Not HttpOnly: core/theme.js reads it when the browser restores a
        // page from its back/forward cache, so that page shows the latest choice.
        setcookie(self::COOKIE, $value, [
            'expires' => $expires,
            'path' => '/',
            'secure' => Request::secureCookies(),
            'httponly' => false,
            'samesite' => 'Lax',
        ]);
    }
}
