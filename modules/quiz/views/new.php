<?php
declare(strict_types=1);

/**
 * @var array{title:string,description:string,visibility:string,text:string} $values
 * @var list<string> $errors
 * @var array{lesson:int,total:int,lessons:int} $limits
 */
?>
<div class="quiz" id="quiz-new">
    <p class="eyebrow">Infini Quiz</p>
    <h1 class="page-title">New course</h1>
    <p class="lede">Paste your notes or study material. Each lesson becomes something you can be quizzed on.</p>
    <p class="muted"><a href="<?= e(url('/quiz')) ?>">All courses</a></p>

    <?php if ($errors !== []): ?>
        <div class="alert alert-error" role="alert">
            <ul class="quiz-errors">
                <?php foreach ($errors as $error): ?>
                    <li><?= e($error) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <form method="post" action="<?= e(url('/quiz/new')) ?>" class="quiz-new-form">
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
        </div>
        <fieldset class="field quiz-visibility">
            <legend>Who can open it</legend>
            <label>
                <input type="radio" name="visibility" value="private"<?= $values['visibility'] === 'private' ? ' checked' : '' ?>>
                <strong>Private</strong>: only you, when you're signed in.
            </label>
            <label>
                <input type="radio" name="visibility" value="public"<?= $values['visibility'] === 'public' ? ' checked' : '' ?>>
                <strong>Public</strong>: anyone with the link. It isn't listed on the course list. You can change this later.
            </label>
        </fieldset>
        <button type="submit" class="btn">Create course</button>
    </form>
</div>
