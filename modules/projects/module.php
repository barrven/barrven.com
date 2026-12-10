<?php

declare(strict_types=1);

use Core\Modules;
use Core\View;

return [
    'title' => 'Projects',
    'nav' => 'Projects',
    'order' => 1,
    'sitemap' => static fn (): array => [['loc' => '/projects']],
    'routes' => [
        ['GET', '/projects', static fn (): Core\Response => View::page('projects', 'projects', [
            'projects' => Modules::projects(),
        ], [
            'title' => 'Projects: web apps, scripts and practice projects',
            'description' => 'Small web apps I built: a tier list maker, a scale randomizer, a drone and metronome for brass practice and a quiz generator, the Cat-GPT chatbot, plus older practice projects with demo videos.',
        ])],
    ],
];
