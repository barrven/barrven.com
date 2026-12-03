<?php

declare(strict_types=1);

namespace Modules\Blog;

use Core\FrontMatter;
use Core\Markdown;

/**
 * Where posts come from. Today: Markdown files in modules/blog/posts/,
 * one per post, the filename (minus .md) being the URL slug. Everything
 * else in the app talks to this class, so a CMS can later swap the
 * storage (database, API) without touching controllers or views.
 */
final class PostStore
{
    /** @var list<Post>|null */
    private ?array $posts = null;

    public function __construct(
        private readonly string $dir = __DIR__ . '/posts',
        private readonly bool $includeDrafts = false,
    ) {
    }

    /** Drafts are visible while developing, hidden in production. */
    public static function default(): self
    {
        return new self(includeDrafts: APP_ENV !== 'production');
    }

    /** All posts, newest first. @return list<Post> */
    public function all(): array
    {
        if ($this->posts !== null) {
            return $this->posts;
        }

        $posts = [];
        foreach (glob($this->dir . '/*.md') ?: [] as $file) {
            $slug = basename($file, '.md');
            if (!self::validSlug($slug)) {
                continue;
            }
            $post = $this->load($slug, $file);
            if ($post !== null && ($this->includeDrafts || !$post->draft)) {
                $posts[] = $post;
            }
        }

        usort($posts, static fn (Post $a, Post $b): int => [$b->date, $a->slug] <=> [$a->date, $b->slug]);

        return $this->posts = $posts;
    }

    public function find(string $slug): ?Post
    {
        foreach ($this->all() as $post) {
            if ($post->slug === $slug) {
                return $post;
            }
        }

        return null;
    }

    /** @return list<Post> */
    public function byTag(string $tag): array
    {
        $tag = strtolower($tag);

        return array_values(array_filter(
            $this->all(),
            static fn (Post $p): bool => in_array($tag, array_map('strtolower', $p->tags), true),
        ));
    }

    /** Tag => number of posts, most used first. @return array<string,int> */
    public function tags(): array
    {
        $counts = [];
        foreach ($this->all() as $post) {
            foreach ($post->tags as $tag) {
                $key = strtolower($tag);
                $counts[$key] = ($counts[$key] ?? 0) + 1;
            }
        }
        arsort($counts);

        return $counts;
    }

    /** Neighbouring posts in date order. @return array{newer: ?Post, older: ?Post} */
    public function adjacent(Post $post): array
    {
        $all = $this->all();
        foreach ($all as $i => $p) {
            if ($p->slug === $post->slug) {
                return ['newer' => $all[$i - 1] ?? null, 'older' => $all[$i + 1] ?? null];
            }
        }

        return ['newer' => null, 'older' => null];
    }

    public static function validSlug(string $slug): bool
    {
        return preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug) === 1;
    }

    private function load(string $slug, string $file): ?Post
    {
        $raw = file_get_contents($file);
        if ($raw === false) {
            return null;
        }

        ['meta' => $meta, 'body' => $body] = FrontMatter::parse($raw);

        $date = $this->date($meta['date'] ?? null) ?? new \DateTimeImmutable('@' . (int) filemtime($file));
        $title = trim((string) ($meta['title'] ?? ''));
        if ($title === '') {
            $title = ucfirst(str_replace('-', ' ', $slug));
        }

        $summary = trim((string) ($meta['summary'] ?? ''));
        if ($summary === '') {
            $plain = Markdown::plainText($body);
            $summary = mb_strlen($plain) > 200 ? rtrim(mb_substr($plain, 0, 200)) . '…' : $plain;
        }

        $tags = $meta['tags'] ?? [];
        $tags = array_values(array_filter(array_map(
            static fn ($t): string => strtolower(trim((string) $t)),
            is_array($tags) ? $tags : explode(',', (string) $tags),
        ), static fn (string $t): bool => preg_match('/^[a-z0-9][a-z0-9-]*$/', $t) === 1));

        return new Post(
            slug: $slug,
            title: $title,
            date: $date,
            summary: $summary,
            tags: $tags,
            draft: (bool) ($meta['draft'] ?? false),
            markdown: $body,
            updated: $this->date($meta['updated'] ?? null),
        );
    }

    private function date(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        try {
            return new \DateTimeImmutable($value);
        } catch (\Exception) {
            return null;
        }
    }
}
