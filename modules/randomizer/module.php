<?php

declare(strict_types=1);

use Modules\Randomizer\Controller;

return [
    'title' => 'Scale Randomizer',
    'description' => 'Random scales to play from memory, with suggested articulations, arpeggios and sheet music. CF Audition layout (four at a time, with a progress bar) and a custom layout.',
    'nav' => null,  // listed under Projects only
    'url' => '/randomizer',
    'project' => true,
    'order' => 30,
    'sitemap' => static fn (): array => [['loc' => '/randomizer']],
    'routes' => [
        ['GET', '/randomizer', [Controller::class, 'index']],
        ['POST', '/randomizer/feedback', [Controller::class, 'feedback']],
        ['POST', '/randomizer/state', [Controller::class, 'saveState']],
        ['POST', '/randomizer/etude', [Controller::class, 'etude']],
        ['GET', '/randomizer/etude/{id:[A-Za-z0-9-]+}', [Controller::class, 'etudeJob']],
        ['POST', '/randomizer/etudes', [Controller::class, 'saveEtude']],
        ['GET', '/randomizer/etudes/{id:\d+}', [Controller::class, 'savedEtude']],
        ['POST', '/randomizer/etudes/{id:\d+}/delete', [Controller::class, 'deleteEtude']],
        ['GET', '/randomizer/mxml/{file:[A-Za-z0-9.-]+\.musicxml}', [Controller::class, 'sheet']],
    ],
    'redirects' => [
        '/randomizer.php' => '/randomizer',
    ],
];
