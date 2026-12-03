<?php

declare(strict_types=1);

use Modules\Quiz\Controller;

return [
    'title' => 'Infini Quiz',
    'description' => 'Pick a course and lesson and get an endless stream of multiple-choice questions generated from the lesson transcript, each with an explanation. Currently includes CompTIA A+ Core 1.',
    'nav' => null,  // listed under Projects only
    'url' => '/quiz',
    'project' => true,
    'order' => 40,
    'routes' => [
        ['GET', '/quiz', [Controller::class, 'index']],
        ['GET', '/quiz/lesson', [Controller::class, 'lesson']],
        ['POST', '/quiz/api/question', [Controller::class, 'question']],
    ],
];
