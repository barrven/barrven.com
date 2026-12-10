<?php
declare(strict_types=1);

/**
 * @var array{title:string,description:string,visibility:string,text:string} $values
 * @var list<string> $errors
 * @var string|null $editing the slug of the course being edited, or null for a new one
 * @var array{lesson:int,total:int,lessons:int} $limits
 */
?>
<div class="quiz" id="quiz-new">
    <p class="eyebrow">Infini Quiz</p>
<?php if ($editing === null): ?>
    <h1 class="page-title">New course</h1>
    <p class="lede">Paste your notes or study material. Each lesson becomes something you can be quizzed on.</p>
    <p class="muted"><a href="<?= e(url('/quiz')) ?>">All courses</a></p>
<?php else: ?>
    <h1 class="page-title">Edit course</h1>
    <p class="lede">Change the title, description or text. The course keeps its link, and who can open it stays as it is.</p>
    <p class="muted"><a href="<?= e(url('/quiz/' . $editing)) ?>">Back to the course</a></p>
<?php endif; ?>

    <?php if ($errors !== []): ?>
        <div class="alert alert-error" role="alert">
            <ul class="quiz-errors">
                <?php foreach ($errors as $error): ?>
                    <li><?= e($error) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <form method="post" action="<?= e(url($editing === null ? '/quiz/new' : '/quiz/edit/' . $editing)) ?>" class="quiz-new-form">
        <?= csrf_field() ?>
        <div class="field">
            <label for="title">Title</label>
            <input class="input" type="text" id="title" name="title" value="<?= e($values['title']) ?>" maxlength="200" required autofocus>
        </div>
        <div class="field">
            <label for="description">Description <span class="hint">(optional)</span></label>
            <textarea class="input" id="description" name="description" rows="2" maxlength="2000"><?= e($values['description']) ?></textarea>
        </div>
        <div class="field">
            <label for="text">Text</label>
            <textarea class="input quiz-new-text" id="text" name="text" rows="16" required><?= e($values['text']) ?></textarea>
            <p class="hint">
                Split it into lessons with headings: <code># Section</code> starts a section and
                <code>## Lesson</code> starts a lesson. With no headings, it is one lesson.
                A lesson can be up to <?= e(number_format($limits['lesson'])) ?> characters, the whole course
                <?= e(number_format($limits['total'])) ?>, and at most <?= e($limits['lessons']) ?> lessons.
                Questions are written by an AI model from your text, so keep it to what you want quizzed on.
            </p>
<?php if ($editing !== null): ?>
            <p class="hint">
                A lesson whose title you keep keeps its link. Renaming a lesson gives it a new link, and
                the stats saved in browsers for the old one no longer apply.
            </p>
<?php endif; ?>
        </div>
<?php if ($editing === null): ?>
        <fieldset class="field quiz-visibility">
            <legend>Who can open it</legend>
            <label>
                <input type="radio" name="visibility" value="private"<?= $values['visibility'] === 'private' ? ' checked' : '' ?>>
                <strong>Private</strong>: only you, when you're signed in.
            </label>
            <label>
                <input type="radio" name="visibility" value="public"<?= $values['visibility'] === 'public' ? ' checked' : '' ?>>
                <strong>Public</strong>: anyone can open it, and it is shown on the public course list. You can change this later.
            </label>
        </fieldset>
<?php endif; ?>
        <button type="submit" class="btn"><?= $editing === null ? 'Create course' : 'Save changes' ?></button>
<?php if ($editing !== null): ?>
        <a class="btn btn-secondary" href="<?= e(url('/quiz/' . $editing)) ?>">Cancel</a>
<?php endif; ?>
    </form>
</div>
