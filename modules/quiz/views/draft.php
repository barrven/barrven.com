<?php
declare(strict_types=1);

use Modules\Quiz\CourseWriter;
use Modules\Quiz\LessonText;

/**
 * One page for the three steps of a draft: planning, editing the outline, writing and review.
 *
 * @var array<string,mixed> $draft from CourseDrafts::get()
 * @var list<string> $errors
 */
$base = url('/quiz/generate/' . $draft['id']);
$written = count(array_filter($draft['lessons'], static fn (array $l): bool => $l['content'] !== null));
$total = count($draft['lessons']);
$step = $draft['sections'] === null ? 'outline' : ($total === 0 ? 'plan' : ($written < $total ? 'write' : 'review'));

/** One row of the outline editor. Without JavaScript, clearing a title removes the row. */
$row = static function (string $kind, string $title, string $covers): void { ?>
    <li class="quiz-outline-row quiz-outline-<?= e($kind) ?>" data-row="<?= e($kind) ?>">
        <input type="hidden" name="kind[]" value="<?= e($kind) ?>">
        <div class="quiz-outline-fields">
            <input class="input" type="text" name="row[]" value="<?= e($title) ?>" maxlength="<?= CourseWriter::MAX_TITLE ?>"
                   aria-label="<?= $kind === 'section' ? 'Section title' : 'Lesson title' ?>" placeholder="<?= $kind === 'section' ? 'Section title' : 'Lesson title' ?>">
            <?php if ($kind === 'lesson'): ?>
                <input class="input quiz-outline-covers" type="text" name="covers[]" value="<?= e($covers) ?>" maxlength="<?= CourseWriter::MAX_COVERS ?>"
                       aria-label="What the lesson covers" placeholder="What it covers (optional)">
            <?php else: ?>
                <input type="hidden" name="covers[]" value="">
            <?php endif; ?>
        </div>
        <div class="quiz-outline-buttons" data-row-buttons hidden>
            <button type="button" class="quiz-action" data-move="up" aria-label="Move up" title="Move up">&uarr;</button>
            <button type="button" class="quiz-action" data-move="down" aria-label="Move down" title="Move down">&darr;</button>
            <button type="button" class="quiz-action" data-remove aria-label="Remove" title="Remove">&times;</button>
        </div>
    </li>
<?php };
?>
<div class="quiz" id="quiz-draft" data-step="<?= e($step) ?>" data-base="<?= e($base) ?>" data-size="<?= e($draft['size']) ?>">
    <p class="eyebrow">Infini Quiz &middot; Draft</p>
    <h1 class="page-title"><?= e($draft['title'] !== '' ? $draft['title'] : 'Planning your course') ?></h1>
    <p class="muted"><?= e($draft['topic']) ?> &middot; <?= e(CourseWriter::LEVELS[$draft['level']] ?? '') ?> &middot; <a href="<?= e(url('/quiz/generate')) ?>">Generate a course</a></p>

    <?php if ($errors !== []): ?>
        <div class="alert alert-error" role="alert">
            <ul class="quiz-errors"><?php foreach ($errors as $error): ?><li><?= e($error) ?></li><?php endforeach; ?></ul>
        </div>
    <?php endif; ?>
    <noscript><p class="alert">Planning and writing a course needs JavaScript.</p></noscript>

    <?php if ($step === 'outline' || $step === 'write'): ?>
        <p class="quiz-write-status" data-status role="status"></p>
        <div class="progress-bar quiz-write-bar" data-progress role="progressbar" aria-label="Progress" aria-valuemin="0" aria-valuemax="100" hidden><div class="progress"></div></div>
        <p class="btn-row"><button type="button" class="btn" data-retry hidden>Try again</button></p>
    <?php endif; ?>

    <?php if ($step === 'plan'): ?>
        <p>This is the plan. Rename, remove, add or reorder anything, then have the lessons written.</p>
        <form method="post" action="<?= e($base . '/plan') ?>" data-outline>
            <?= csrf_field() ?>
            <div class="field">
                <label for="title">Course title</label>
                <input class="input" type="text" id="title" name="title" value="<?= e($draft['title']) ?>" maxlength="<?= CourseWriter::MAX_TITLE ?>" required>
            </div>
            <div class="field">
                <label for="description">Description</label>
                <textarea class="input" id="description" name="description" rows="2" maxlength="<?= CourseWriter::MAX_DESCRIPTION ?>"><?= e($draft['description']) ?></textarea>
            </div>
            <ul class="quiz-outline" data-rows data-max="<?= CourseWriter::MAX_LESSONS ?>">
                <?php foreach ($draft['sections'] as $section) {
                    $row('section', $section['title'], '');
                    foreach ($section['lessons'] as $lesson) {
                        $row('lesson', $lesson['title'], $lesson['covers']);
                    }
                } ?>
            </ul>
            <template data-template="section"><?php $row('section', '', ''); ?></template>
            <template data-template="lesson"><?php $row('lesson', '', ''); ?></template>
            <p class="btn-row" data-row-buttons hidden>
                <button type="button" class="btn btn-secondary btn-sm" data-add="lesson">Add a lesson</button>
                <button type="button" class="btn btn-secondary btn-sm" data-add="section">Add a section</button>
            </p>
            <p class="hint" data-count role="status">At most <?= CourseWriter::MAX_LESSONS ?> lessons. Clear a title to remove it.</p>
            <button type="submit" class="btn">Write the lessons</button>
        </form>
    <?php elseif ($step === 'write' || $step === 'review'): ?>
        <?php if ($step === 'review'): ?>
            <p>All the lessons are written. Read them through: an AI can get things wrong, and the quiz will ask about whatever the text says.</p>
            <p class="quiz-write-status" data-status role="status"></p>
            <div class="progress-bar quiz-write-bar" data-progress role="progressbar" aria-label="Progress" aria-valuemin="0" aria-valuemax="100" hidden><div class="progress"></div></div>
            <form method="post" action="<?= e($base . '/publish') ?>">
                <?= csrf_field() ?>
                <p><label><input type="checkbox" name="pictures" value="1" checked> Add pictures from Wikimedia Commons. You can replace or remove them.</label></p>
                <button type="submit" class="btn">Save as a private course</button>
                <p class="hint">You can edit the text and choose to share it afterwards.</p>
            </form>
        <?php endif; ?>
        <ol class="quiz-draft-lessons">
            <?php foreach ($draft['lessons'] as $i => $lesson): ?>
                <?php if ($i === 0 || $draft['lessons'][$i - 1]['section_no'] !== $lesson['section_no']): ?>
                    <li class="quiz-draft-section"><?= e($lesson['section']) ?></li>
                <?php endif; ?>
                <li data-lesson="<?= $lesson['position'] ?>" id="lesson-<?= $lesson['position'] ?>">
                    <?php if ($lesson['content'] !== null): ?>
                        <details class="quiz-draft-lesson">
                            <summary><?= $lesson['position'] ?>. <?= e($lesson['title']) ?> <span class="quiz-read-mark" data-lesson-status>&#10003; Written</span></summary>
                            <div class="prose quiz-study-text"><?= LessonText::html($lesson['content']) /* escapes all source text */ ?></div>
                            <?php if ($step === 'review'): ?>
                                <p><button type="button" class="btn btn-secondary btn-sm" data-rewrite="<?= $lesson['position'] ?>">Write this lesson again</button></p>
                            <?php endif; ?>
                        </details>
                    <?php else: ?>
                        <p class="quiz-draft-lesson"><?= $lesson['position'] ?>. <?= e($lesson['title']) ?> <span class="muted" data-lesson-status>Waiting</span></p>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ol>
    <?php endif; ?>

    <details class="quiz-delete">
        <summary>Delete this draft</summary>
        <form method="post" action="<?= e($base . '/delete') ?>">
            <?= csrf_field() ?>
            <p>This deletes the plan and everything written so far.</p>
            <button type="submit" class="btn btn-danger">Yes, delete it</button>
        </form>
    </details>
</div>
