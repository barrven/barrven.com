<?php
declare(strict_types=1);

/** @var array{course:string,courseTitle:string,section:string,sectionPosition:int,lesson:string,title:string,position:int,content:string,readable:bool} $lesson */
/** @var bool $testMode */
/** @var string|null $loginUrl null when signed in to a site account */
$courseUrl = url('/quiz/' . $lesson['course']);
$section = 'Section ' . $lesson['sectionPosition'] . ': ' . $lesson['section'];
?>
<div class="quiz quiz-lesson" id="quiz-lesson" data-api="<?= e($courseUrl . '/' . $lesson['lesson'] . '/question') ?>"
     data-rating="<?= e($courseUrl . '/' . $lesson['lesson'] . '/rating') ?>"
     data-flag="<?= e($courseUrl . '/' . $lesson['lesson'] . '/flag') ?>"
     data-questions="<?= e($courseUrl . '/' . $lesson['lesson'] . '/questions/') ?>"
     data-login="<?= e($loginUrl === null ? '' : url($loginUrl)) ?>" data-max-comment="<?= Modules\Quiz\QuestionStore::MAX_COMMENT ?>"
     data-course="<?= e($lesson['course']) ?>" data-lesson="<?= e($lesson['lesson']) ?>"
     data-title="<?= e($lesson['title']) ?>" data-section="<?= e($section) ?>">
    <p class="eyebrow">Infini Quiz</p>
    <h1 class="page-title"><?= e($lesson['position']) ?>. <?= e($lesson['title']) ?></h1>
    <p class="muted"><?= e($lesson['courseTitle']) ?> &middot; <?= e($section) ?> &middot; <a href="<?= e($courseUrl) ?>">All lessons</a><?php if ($lesson['readable']): ?> &middot; <a href="<?= e($courseUrl . '/' . $lesson['lesson'] . '/study') ?>">Read this lesson</a><?php endif; ?></p>

    <?php if ($testMode): ?>
        <p class="alert">Test mode (<code>QUIZ_MODE=test</code>): every question is the same canned example. Remove it from <code>.env</code> for generated questions.</p>
    <?php endif; ?>

    <p class="muted quiz-lesson-stats" id="lessonStats" aria-live="polite"></p>

    <div id="inputGroup"></div>
    <div id="btnGroup" class="btn-row" hidden>
        <button id="btnSubmit" class="btn" type="button">Submit</button>
        <button id="btnNext" class="btn btn-secondary" type="button">Next</button>
    </div>
    <div id="comments"></div>
</div>
