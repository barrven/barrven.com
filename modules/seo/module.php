<?php

declare(strict_types=1);

use Modules\Seo\Controller;

// robots.txt and sitemap.xml. The sitemap is the sum of every module's
// 'sitemap' entry (see Core\Modules); this module lists nothing itself.
return [
    'title' => 'SEO',
    'nav' => null,
    'project' => false,
    'order' => 960,
    'routes' => [
        ['GET', '/robots.txt', [Controller::class, 'robots']],
        ['GET', '/sitemap.xml', [Controller::class, 'sitemap']],
    ],
];
