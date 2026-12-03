<?php

declare(strict_types=1);

use Modules\Blog\Controller;

return [
    'title' => 'Blog',
    'nav' => 'Blog',
    'url' => '/blog',
    'order' => 50,
    'routes' => [
        ['GET', '/blog', [Controller::class, 'index']],
        ['GET', '/blog/feed.xml', [Controller::class, 'feed']],
        ['GET', '/blog/tag/{tag:[a-z0-9-]+}', [Controller::class, 'tag']],
        ['GET', '/blog/{slug:[a-z0-9-]+}', [Controller::class, 'show']],
    ],
];
