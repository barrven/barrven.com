<?php

declare(strict_types=1);

use Core\View;

return [
    'title' => 'Home',
    'nav' => 'Home',
    'url' => '/',
    'order' => 0,
    'routes' => [
        ['GET', '/', static fn (): Core\Response => View::page('home', 'home', ['turnstileKey' => (string) getenv('TURNSTILE_SITE_KEY')], [
            'styles' => ['home/home.css'],
            'scripts' => ['home/contact.js'],
        ])],
        ['POST', '/contact', [Modules\Home\ContactController::class, 'send']],
    ],
];
