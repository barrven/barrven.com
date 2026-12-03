<?php

declare(strict_types=1);

use Core\Modules;
use Core\View;

return [
    'title' => 'Projects',
    'nav' => 'Projects',
    'order' => 1,
    'routes' => [
        ['GET', '/projects', static fn (): Core\Response => View::page('projects', 'projects', [
            'projects' => Modules::projects(),
        ], ['title' => 'Projects'])],
    ],
];
