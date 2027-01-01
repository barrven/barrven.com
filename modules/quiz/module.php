<?php

declare(strict_types=1);

use Modules\Quiz\Controller;
use Core\Db;
use Modules\Quiz\CourseStore;

return [
    'title' => 'Infini Quiz',
    'description' => 'Pick a course and lesson and get an endless stream of multiple-choice questions generated from the lesson transcript, each with an explanation. Currently includes CompTIA A+ Core 1.',
    'nav' => null,  // listed under Projects only
    'url' => '/quiz',
    'project' => true,
    'order' => 40,
    // The index and the built-in courses; user-made courses and lessons are noindex.
    'sitemap' => static function (): array {
        $entries = [['loc' => '/quiz']];
        foreach ((new CourseStore(Db::module('quiz')))->listed() as $course) {
            $entries[] = ['loc' => '/quiz/' . $course['slug']];
        }

        return $entries;
    },
    // Slug routes (decisions.md D15). A fixed route under /quiz (like /quiz/new)
    // must be listed before them, and its word added to
    // CourseImport::RESERVED, because the router takes the first match.
    'routes' => [
        ['GET', '/quiz', [Controller::class, 'index']],
        ['GET', '/quiz/new', [Controller::class, 'newCourse']],
        ['POST', '/quiz/new', [Controller::class, 'create']],
        ['GET', '/quiz/edit/{course:' . CourseStore::SLUG . '}', [Controller::class, 'edit']],
        ['POST', '/quiz/edit/{course:' . CourseStore::SLUG . '}', [Controller::class, 'update']],
        ['GET', '/quiz/{course:' . CourseStore::SLUG . '}', [Controller::class, 'course']],
        ['GET', '/quiz/{course:' . CourseStore::SLUG . '}/{lesson:' . CourseStore::SLUG . '}', [Controller::class, 'lesson']],
        ['GET', '/quiz/{course:' . CourseStore::SLUG . '}/{lesson:' . CourseStore::SLUG . '}/study', [Controller::class, 'study']],
        ['POST', '/quiz/{course:' . CourseStore::SLUG . '}/visibility', [Controller::class, 'visibility']],
        ['POST', '/quiz/{course:' . CourseStore::SLUG . '}/delete', [Controller::class, 'delete']],
        ['POST', '/quiz/{course:' . CourseStore::SLUG . '}/{lesson:' . CourseStore::SLUG . '}/question', [Controller::class, 'question']],
        ['POST', '/quiz/{course:' . CourseStore::SLUG . '}/{lesson:' . CourseStore::SLUG . '}/rating', [Controller::class, 'rating']],
        ['POST', '/quiz/{course:' . CourseStore::SLUG . '}/{lesson:' . CourseStore::SLUG . '}/flag', [Controller::class, 'flag']],
        ['POST', '/quiz/{course:' . CourseStore::SLUG . '}/{lesson:' . CourseStore::SLUG . '}/questions/{question:\d+}/compare', [Controller::class, 'compare']],
        ['GET', '/quiz/{course:' . CourseStore::SLUG . '}/{lesson:' . CourseStore::SLUG . '}/questions/{question:\d+}/comments', [Controller::class, 'comments']],
        ['POST', '/quiz/{course:' . CourseStore::SLUG . '}/{lesson:' . CourseStore::SLUG . '}/questions/{question:\d+}/comments', [Controller::class, 'addComment']],
        ['POST', '/quiz/{course:' . CourseStore::SLUG . '}/{lesson:' . CourseStore::SLUG . '}/questions/{question:\d+}/comments/{comment:\d+}/delete', [Controller::class, 'deleteComment']],
    ],
];
