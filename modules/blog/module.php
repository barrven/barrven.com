<?php

declare(strict_types=1);

use Modules\Blog\Controller;
use Modules\Blog\PostStore;

return [
    'title' => 'Blog',
    'nav' => 'Blog',
    'url' => '/blog',
    'order' => 50,
    'sitemap' => static function (): array {
        $entries = [['loc' => '/blog']];
        foreach (PostStore::default()->all() as $post) {
            $entries[] = ['loc' => $post->url(), 'lastmod' => ($post->updated ?? $post->date)->format('Y-m-d')];
        }

        return $entries;
    },
    'routes' => [
        ['GET', '/blog', [Controller::class, 'index']],
        ['GET', '/blog/feed.xml', [Controller::class, 'feed']],
        ['GET', '/blog/tag/{tag:[a-z0-9-]+}', [Controller::class, 'tag']],
        ['GET', '/blog/{slug:[a-z0-9-]+}', [Controller::class, 'show']],
    ],
];
