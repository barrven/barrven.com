<?php

declare(strict_types=1);

use Core\View;

return [
    'title' => 'Home',
    'nav' => 'Home',
    'url' => '/',
    'order' => 0,
    'routes' => [
        ['GET', '/', static fn (): Core\Response => View::page('home', 'home', [], ['styles' => ['home/home.css']])],
        ['POST', '/contact', [Modules\Home\ContactController::class, 'send']],
    ],
];
