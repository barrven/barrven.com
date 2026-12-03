<?php

declare(strict_types=1);

use Core\View;

$page = static fn (string $tab): Closure => static fn (): Core\Response => View::page('resume', 'index', ['tab' => $tab], [
    'title' => 'Resume',
    'styles' => ['resume/resume.css'],
    'scripts' => ['resume/resume.js'],
]);

return [
    'title' => 'Resume',
    'nav' => 'Resume',
    'url' => '/resume',
    'order' => 40,
    'routes' => [
        ['GET', '/resume', $page('it')],
        ['GET', '/resume/it-support', $page('it')],
        ['GET', '/resume/developer', $page('dev')],
        ['GET', '/resume/music', $page('music')],
    ],
];
