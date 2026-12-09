<?php

declare(strict_types=1);

use Core\Seo;
use Core\View;

return [
    'title' => 'Home',
    'nav' => 'Home',
    'url' => '/',
    'order' => 0,
    'sitemap' => static fn (): array => [['loc' => '/']],
    'routes' => [
        ['GET', '/', static fn (): Core\Response => View::page('home', 'home', [], [
            'styles' => ['home/home.css'],
            'titleFull' => 'Barrven: IT generalist, automations developer and trombonist',
            'description' => 'IT generalist, automations developer and professional trombonist. Five years in IT support and systems administration, seven building software, twenty performing.',
            'jsonld' => [
                ['@type' => 'WebSite', 'name' => APP_NAME, 'url' => Seo::origin() . '/'],
                Seo::person(),
            ],
        ])],
        ['POST', '/contact', [Modules\Home\ContactController::class, 'send']],
    ],
];
