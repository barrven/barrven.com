<?php

declare(strict_types=1);

use Modules\Tierlist\AuthController;
use Modules\Tierlist\Controller;
use Modules\Tierlist\ShowdownController;

$list = '/tierlist/api/lists/{id:\d+}';

return [
    'title' => 'Tier List Maker',
    'description' => 'Upload images such as memes or cool cars and organize them into a tier list.',
    'nav' => null,  // listed under Projects only
    'url' => '/tierlist',
    'project' => true,
    'order' => 10,
    'routes' => [
        // Pages
        ['GET', '/tierlist', [Controller::class, 'dashboard']],
        ['GET', '/tierlist/login', [AuthController::class, 'loginForm']],
        ['POST', '/tierlist/login', [AuthController::class, 'login']],
        ['POST', '/tierlist/logout', [AuthController::class, 'logout']],
        ['GET', '/tierlist/register', [AuthController::class, 'registerForm']],
        ['POST', '/tierlist/register', [AuthController::class, 'register']],
        ['GET', '/tierlist/forgot', [AuthController::class, 'forgotForm']],
        ['POST', '/tierlist/forgot', [AuthController::class, 'forgot']],
        ['GET', '/tierlist/reset', [AuthController::class, 'resetForm']],
        ['POST', '/tierlist/reset', [AuthController::class, 'reset']],
        ['GET', '/tierlist/lists/{id:\d+}', [Controller::class, 'editor']],
        ['GET', '/tierlist/lists/{id:\d+}/showdown', [ShowdownController::class, 'host']],

        // Final Showdown: voters need only the room code, not a tier list sign-in
        ['GET', '/tierlist/join', [ShowdownController::class, 'joinForm']],
        ['POST', '/tierlist/join', [ShowdownController::class, 'join']],
        ['GET', '/tierlist/showdown/{code:[A-Za-z0-9]{6}}', [ShowdownController::class, 'room']],
        ['GET', '/tierlist/showdown/{code:[A-Za-z0-9]{6}}/files/{name:[a-f0-9]{32}\.[a-z0-9]{2,5}}', [ShowdownController::class, 'file']],

        // JSON API (all POSTs need the CSRF token; site.fetch() sends it)
        ['GET', '/tierlist/api/lists', [Controller::class, 'listLists']],
        ['POST', '/tierlist/api/lists', [Controller::class, 'createList']],
        ['POST', "$list/rename", [Controller::class, 'renameList']],
        ['POST', "$list/delete",[Controller::class, 'deleteList']],
        ['POST', "$list/files", [Controller::class, 'addFiles']],
        ['POST', "$list/files/delete", [Controller::class, 'deleteFiles']],
        ['GET', "$list/tiers", [Controller::class, 'loadTiers']],
        ['POST', "$list/tiers", [Controller::class, 'saveTiers']],
        ['POST', "$list/tiers/reset", [Controller::class, 'resetTiers']],
        ['POST', "$list/showdown/start", [ShowdownController::class, 'start']],
        ['POST', "$list/showdown/start-voting", [ShowdownController::class, 'startVoting']],
        ['POST', "$list/showdown/end", [ShowdownController::class, 'end']],
        ['POST', "$list/showdown/cancel", [ShowdownController::class, 'cancel']],
        ['GET', '/tierlist/api/showdown/{code:[A-Za-z0-9]{6}}/status', [ShowdownController::class, 'status']],
        ['POST', '/tierlist/api/showdown/{code:[A-Za-z0-9]{6}}/rank', [ShowdownController::class, 'rank']],

        // Uploaded media, served only to its owner
        ['GET', '/tierlist/files/{name:[a-f0-9]{32}\.[a-z0-9]{2,5}}', [Controller::class, 'file']],
    ],
    'redirects' => [
        '/tierlist.php' => '/tierlist',
    ],
];
