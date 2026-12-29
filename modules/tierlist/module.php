<?php

declare(strict_types=1);

use Modules\Tierlist\Controller;
use Modules\Tierlist\SharedListController;
use Modules\Tierlist\ShowdownController;
use Modules\Tierlist\TierVoteController;

$list = '/tierlist/api/lists/{id:\d+}';
$vote = '/tierlist/vote/{code:\d{4}}';
$shared = '/tierlist/shared/{token:[a-f0-9]{32}}';
$media = '{name:[a-f0-9]{32}\.[a-z0-9]{2,5}}';

return [
    'title' => 'Tier List Maker',
    'description' => 'Upload images such as memes or cool cars and organize them into a tier list.',
    'nav' => null,  // listed under Projects only
    'url' => '/tierlist',
    'project' => true,
    'order' => 10,
    'routes' => [
        // Pages (sign-in is the shared site account: /account/login, modules/account)
        ['GET', '/tierlist', [Controller::class, 'dashboard']],
        ['GET', '/tierlist/lists/{id:\d+}', [Controller::class, 'editor']],
        ['GET', '/tierlist/lists/{id:\d+}/showdown', [ShowdownController::class, 'host']],
        ['GET', '/tierlist/lists/{id:\d+}/vote', [TierVoteController::class, 'host']],

        // Rooms (Final Showdown and group vote): voters need only the room code, not a sign-in
        ['GET', '/tierlist/join', [ShowdownController::class, 'joinForm']],
        ['POST', '/tierlist/join', [ShowdownController::class, 'join']],
        ['GET', '/tierlist/showdown/{code:\d{4}}', [ShowdownController::class, 'room']],
        ['GET', '/tierlist/showdown/{code:\d{4}}/files/{name:[a-f0-9]{32}\.[a-z0-9]{2,5}}', [ShowdownController::class, 'file']],
        ['GET', $vote, [TierVoteController::class, 'room']],
        ['GET', "$vote/files/$media", [TierVoteController::class, 'file']],
        ['GET', "$vote/thumbs/$media", [TierVoteController::class, 'thumb']],

        // Share links: anyone with the link can view the list, not change it
        ['GET', $shared, [SharedListController::class, 'view']],
        ['GET', "$shared/files/$media", [SharedListController::class, 'file']],
        ['GET', "$shared/thumbs/$media", [SharedListController::class, 'thumb']],
        ['GET', "$shared/preview/{item:[a-f0-9]{32}}.jpg", [SharedListController::class, 'preview']],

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
        ['POST', "$list/share", [SharedListController::class, 'start']],
        ['POST', "$list/share/stop", [SharedListController::class, 'stop']],
        ['POST', "$list/showdown/start", [ShowdownController::class, 'start']],
        ['POST', "$list/showdown/start-voting", [ShowdownController::class, 'startVoting']],
        ['POST', "$list/showdown/end", [ShowdownController::class, 'end']],
        ['POST', "$list/showdown/cancel", [ShowdownController::class, 'cancel']],
        ['GET', '/tierlist/api/showdown/{code:\d{4}}/status', [ShowdownController::class, 'status']],
        ['POST', '/tierlist/api/showdown/{code:\d{4}}/rank', [ShowdownController::class, 'rank']],
        ['POST', "$list/vote/start", [TierVoteController::class, 'start']],
        ['POST', "$list/vote/control", [TierVoteController::class, 'control']],
        ['POST', "$list/vote/finish", [TierVoteController::class, 'finish']],
        ['POST', "$list/vote/cancel", [TierVoteController::class, 'cancel']],
        ['GET', '/tierlist/api/vote/{code:\d{4}}/status', [TierVoteController::class, 'status']],
        ['POST', '/tierlist/api/vote/{code:\d{4}}', [TierVoteController::class, 'vote']],

        // Uploaded media, served only to its owner here
        ['GET', '/tierlist/files/{name:[a-f0-9]{32}\.[a-z0-9]{2,5}}', [Controller::class, 'file']],
        ['GET', '/tierlist/thumbs/{name:[a-f0-9]{32}\.[a-z0-9]{2,5}}', [Controller::class, 'thumb']],
    ],
    'redirects' => [
        '/tierlist.php' => '/tierlist',
        '/tierlist/login' => '/account/login?next=/tierlist',
        '/tierlist/register' => '/account/register?next=/tierlist',
    ],
];
