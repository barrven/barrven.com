<?php

declare(strict_types=1);

namespace Core;

/**
 * Search-engine and social-sharing tags for the page <head>, built from the
 * options a module passes to View::page():
 *
 *   description  one or two sentences for results and link previews
 *   titleFull    the whole <title>, without the " · barrven" suffix (home page)
 *   canonical    site path this page's content belongs to (default: its own path,
 *                query string dropped); use it when several URLs show the same page
 *   robots       e.g. 'noindex, follow'; such a page gets no other tags
 *   preview      true: a noindex page still gets link-preview (Open Graph) tags, for
 *                pages people share by link but search engines should skip
 *   imageSize    [width, height] of a large, wide `image`
 *   image        site path of the link-preview image (default: the site icon)
 *   type         Open Graph type, 'website' (default) or 'article'
 *   article      ['published' => DateTimeInterface, 'modified' => ?DateTimeInterface, 'tags' => list<string>]
 *   jsonld       list of schema.org arrays, each written as a JSON-LD block
 *
 * Pages with no `robots` option are indexable unless their module is listed in
 * NOINDEX_MODULES (private or utility pages: accounts, admin, tier list, errors).
 */
final class Seo
{
    public const NOINDEX_MODULES = ['account', 'admin', 'tierlist', 'core'];

    public const DEFAULT_DESCRIPTION = 'Barrven: IT generalist, automations developer and professional trombonist. Resume, blog and small web apps: a tier list maker, a scale randomizer, a drone and metronome, and a quiz generator.';

    public const DEFAULT_IMAGE = '/assets/core/favicon/android-chrome-512x512.png';

    /** The options View::page() hands to the layout: a module's own, plus the noindex default. */
    public static function options(string $module, array $options): array
    {
        if (!array_key_exists('robots', $options) && in_array($module, self::NOINDEX_MODULES, true)) {
            $options['robots'] = 'noindex, nofollow';
        }

        return $options;
    }

    /** The head tags as escaped HTML, one per line, or '' if there is nothing to say. */
    public static function tags(array $options, string $title, string $path): string
    {
        $lines = [];

        $robots = $options['robots'] ?? null;
        if (is_string($robots) && $robots !== '') {
            $lines[] = '<meta name="robots" content="' . e($robots) . '">';
            if (($options['preview'] ?? false) !== true) {
                return '    ' . $lines[0] . "\n";
            }
        }

        $description = (string) ($options['description'] ?? self::DEFAULT_DESCRIPTION);
        $lines[] = '<meta name="description" content="' . e($description) . '">';
        $lines[] = '<link rel="alternate" type="application/rss+xml" title="' . e(APP_NAME) . ' blog" href="/blog/feed.xml">';

        // Absolute URLs need the site's origin; without it (production without
        // APP_URL) leave them out rather than guess from the Host header.
        try {
            $base = Request::baseUrl();
        } catch (\RuntimeException) {
            $base = null;
        }

        if ($base !== null) {
            $canonical = $base . self::path((string) ($options['canonical'] ?? $path));
            $image = $base . self::path((string) ($options['image'] ?? self::DEFAULT_IMAGE));
            $type = ($options['type'] ?? 'website') === 'article' ? 'article' : 'website';

            $lines[] = '<link rel="canonical" href="' . e($canonical) . '">';
            $lines[] = '<meta property="og:site_name" content="' . e(APP_NAME) . '">';
            $lines[] = '<meta property="og:type" content="' . $type . '">';
            $lines[] = '<meta property="og:title" content="' . e($title) . '">';
            $lines[] = '<meta property="og:description" content="' . e($description) . '">';
            $lines[] = '<meta property="og:url" content="' . e($canonical) . '">';
            $lines[] = '<meta property="og:image" content="' . e($image) . '">';
            if (isset($options['imageSize'])) {
                $lines[] = '<meta property="og:image:width" content="' . (int) $options['imageSize'][0] . '">';
                $lines[] = '<meta property="og:image:height" content="' . (int) $options['imageSize'][1] . '">';
            }
            $lines[] = '<meta name="twitter:card" content="' . (isset($options['imageSize']) ? 'summary_large_image' : 'summary') . '">';
            $lines[] = '<meta name="twitter:title" content="' . e($title) . '">';
            $lines[] = '<meta name="twitter:description" content="' . e($description) . '">';
            $lines[] = '<meta name="twitter:image" content="' . e($image) . '">';

            $article = $options['article'] ?? null;
            if ($type === 'article' && is_array($article)) {
                if (($article['published'] ?? null) instanceof \DateTimeInterface) {
                    $lines[] = '<meta property="article:published_time" content="' . e($article['published']->format(DATE_ATOM)) . '">';
                }
                if (($article['modified'] ?? null) instanceof \DateTimeInterface) {
                    $lines[] = '<meta property="article:modified_time" content="' . e($article['modified']->format(DATE_ATOM)) . '">';
                }
                foreach ((array) ($article['tags'] ?? []) as $tag) {
                    $lines[] = '<meta property="article:tag" content="' . e((string) $tag) . '">';
                }
            }

            foreach ((array) ($options['jsonld'] ?? []) as $data) {
                if (is_array($data)) {
                    $lines[] = self::jsonLd($data + ['@context' => 'https://schema.org']);
                }
            }
        }

        return '    ' . implode("\n    ", $lines) . "\n";
    }

    /** schema.org Person for the site's owner, shared by the home page, resume and blog posts. */
    public static function person(): array
    {
        return [
            '@type' => 'Person',
            'name' => 'Barrven',
            'jobTitle' => 'IT generalist and automations developer',
            'description' => 'IT generalist, automations developer and professional trombonist.',
            'url' => self::origin() . '/',
        ];
    }

    /** The site's origin, or '' when it can't be known safely (see tags()). */
    public static function origin(): string
    {
        try {
            return Request::baseUrl();
        } catch (\RuntimeException) {
            return '';
        }
    }

    /** One JSON-LD block. "<" and "&" are escaped so the data can never end the script element. */
    private static function jsonLd(array $data): string
    {
        $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_THROW_ON_ERROR);

        return '<script type="application/ld+json">' . $json . '</script>';
    }

    /** A site path, never an off-site URL: always starts with one "/". */
    private static function path(string $path): string
    {
        return '/' . ltrim($path, '/\\');
    }
}
