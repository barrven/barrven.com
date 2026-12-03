<?php
declare(strict_types=1);

/** @var array{course:string,section:string,detail:string,file:string} $lesson */
/** @var bool $testMode */
$api = url('/quiz/api/question') . '?' . http_build_query(['course' => $lesson['course'], 'detail' => $lesson['detail']]);
?>
<div class="quiz quiz-lesson" id="quiz-lesson" data-api="<?= e($api) ?>"
     data-course="<?= e($lesson['course']) ?>" data-detail="<?= e($lesson['detail']) ?>" data-section="<?= e($lesson['section']) ?>">
    <p class="eyebrow">Infini Quiz</p>
    <h1 class="page-title"><?= e($lesson['detail']) ?></h1>
    <p class="muted"><?= e($lesson['section']) ?> &middot; <a href="<?= e(url('/quiz') . '?' . http_build_query(['course' => $lesson['course']])) ?>">All lessons</a></p>

    <?php if ($testMode): ?>
        <p class="alert">Test mode (<code>QUIZ_MODE=test</code>): every question is the same canned example. Remove it from <code>.env</code> for generated questions.</p>
    <?php endif; ?>

    <p class="muted quiz-lesson-stats" id="lessonStats" aria-live="polite"></p>

    <div id="inputGroup"></div>
    <div id="btnGroup" class="btn-row" hidden>
        <button id="btnSubmit" class="btn" type="button">Submit</button>
        <button id="btnNext" class="btn btn-secondary" type="button">Next</button>
    </div>
</div>
