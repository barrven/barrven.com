<?php

declare(strict_types=1);

use Modules\Quiz\Controller;
use Core\Db;
use Modules\Quiz\CourseStore;
use Modules\Quiz\DraftController;
use Modules\Quiz\ImageController;
use Modules\Quiz\PictureController;
use Modules\Quiz\StudyController;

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
        ['GET', '/quiz/saved', [StudyController::class, 'saved']],
        ['POST', '/quiz/saved/notes/{note:\d+}/delete', [StudyController::class, 'deleteNote']],
        ['GET', '/quiz/generate', [DraftController::class, 'start']],
        ['POST', '/quiz/generate', [DraftController::class, 'create']],
        ['GET', '/quiz/generate/{draft:\d+}', [DraftController::class, 'show']],
        ['GET', '/quiz/generate/{draft:\d+}/state', [DraftController::class, 'state']],
        ['POST', '/quiz/generate/{draft:\d+}/outline', [DraftController::class, 'outline']],
        ['POST', '/quiz/generate/{draft:\d+}/plan', [DraftController::class, 'plan']],
        ['POST', '/quiz/generate/{draft:\d+}/lessons/{lesson:\d+}', [DraftController::class, 'lesson']],
        ['POST', '/quiz/generate/{draft:\d+}/publish', [DraftController::class, 'publish']],
        ['POST', '/quiz/generate/{draft:\d+}/delete', [DraftController::class, 'delete']],
        ['GET', '/quiz/edit/{course:' . CourseStore::SLUG . '}', [Controller::class, 'edit']],
        ['POST', '/quiz/edit/{course:' . CourseStore::SLUG . '}', [Controller::class, 'update']],
        ['POST', '/quiz/edit/{course:' . CourseStore::SLUG . '}/images', [ImageController::class, 'add']],
        ['POST', '/quiz/edit/{course:' . CourseStore::SLUG . '}/images/{image:[0-9a-f]+}', [ImageController::class, 'update']],
        ['POST', '/quiz/edit/{course:' . CourseStore::SLUG . '}/images/{image:[0-9a-f]+}/delete', [ImageController::class, 'delete']],
        ['GET', '/quiz/edit/{course:' . CourseStore::SLUG . '}/pictures', [PictureController::class, 'page']],
        ['POST', '/quiz/edit/{course:' . CourseStore::SLUG . '}/pictures/search', [PictureController::class, 'search']],
        ['POST', '/quiz/edit/{course:' . CourseStore::SLUG . '}/pictures/{lesson:' . CourseStore::SLUG . '}/find', [PictureController::class, 'find']],
        ['POST', '/quiz/edit/{course:' . CourseStore::SLUG . '}/images/{image:[0-9a-f]+}/replace', [PictureController::class, 'replace']],
        ['GET', '/quiz/{course:' . CourseStore::SLUG . '}/images/{image:[0-9a-f]+}', [ImageController::class, 'show']],
        ['GET', '/quiz/{course:' . CourseStore::SLUG . '}', [Controller::class, 'course']],
        ['GET', '/quiz/{course:' . CourseStore::SLUG . '}/{lesson:' . CourseStore::SLUG . '}', [Controller::class, 'lesson']],
        ['GET', '/quiz/{course:' . CourseStore::SLUG . '}/{lesson:' . CourseStore::SLUG . '}/study', [Controller::class, 'study']],
        ['POST', '/quiz/{course:' . CourseStore::SLUG . '}/{lesson:' . CourseStore::SLUG . '}/bookmark', [StudyController::class, 'bookmark']],
        ['POST', '/quiz/{course:' . CourseStore::SLUG . '}/{lesson:' . CourseStore::SLUG . '}/note', [StudyController::class, 'note']],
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
