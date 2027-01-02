<?php
declare(strict_types=1);

/**
 * @var array{title:string,description:string,visibility:string,text:string} $values
 * @var list<string> $errors
 * @var string|null $editing the slug of the course being edited, or null for a new one
 * @var array{lesson:int,total:int,lessons:int} $limits
 * @var list<array<string,mixed>> $images the course's pictures (CourseImages::forPage), when editing
 * @var array{template:string,text:string}|null $prompt the AI prompt box, on a new course only
 */
?>
<div class="quiz" id="quiz-new">
    <p class="eyebrow">Infini Quiz</p>
<?php if ($editing === null): ?>
    <h1 class="page-title">New course</h1>
    <p class="lede">Paste your notes or study material, or attach them as a text or Markdown file. Each lesson becomes a page to read and something you can be quizzed on.</p>
    <p class="muted"><a href="<?= e(url('/quiz')) ?>">All courses</a> &middot; <a href="<?= e(url('/quiz/generate')) ?>">Have the site write it for you</a></p>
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

    <form method="post" action="<?= e(url($editing === null ? '/quiz/new' : '/quiz/edit/' . $editing)) ?>" class="quiz-new-form" enctype="multipart/form-data">
        <?= csrf_field() ?>
        <div class="field">
            <label for="title">Title</label>
            <input class="input" type="text" id="title" name="title" value="<?= e($values['title']) ?>" maxlength="200" required autofocus>
        </div>
        <div class="field">
            <label for="description">Description <span class="hint">(optional)</span></label>
            <textarea class="input" id="description" name="description" rows="2" maxlength="2000"><?= e($values['description']) ?></textarea>
        </div>
<?php if ($prompt !== null): ?>
        <details class="quiz-prompt" data-course-prompt data-template="<?= e($prompt['template']) ?>">
            <summary>No text yet? Use an AI chat of your own</summary>
            <p class="hint">
                This prompt asks an AI chat (Claude, ChatGPT, Gemini, ...) to write a whole course from the
                title and description above, in the format this page reads. Copy it, paste it into the chat,
                then paste the reply into <strong>Text</strong> below. Check what it wrote: questions come only from the text.
            </p>
            <label for="course-prompt">Prompt</label>
            <textarea class="input quiz-new-text quiz-prompt-text" id="course-prompt" rows="12" readonly><?= e($prompt['text']) ?></textarea>
            <p class="quiz-prompt-actions">
                <button type="button" class="btn btn-secondary btn-sm" data-course-prompt-copy hidden>Copy prompt</button>
                <span class="hint" data-course-prompt-status role="status"></span>
            </p>
        </details>
<?php endif; ?>
        <div class="field">
            <label for="text">Text</label>
            <textarea class="input quiz-new-text" id="text" name="text" rows="16"><?= e($values['text']) ?></textarea>
            <p class="hint">
                Split it into lessons with headings: <code># Section</code> starts a section and
                <code>## Lesson</code> starts a lesson. With no headings, it is one lesson.
                A lesson can be up to <?= e(number_format($limits['lesson'])) ?> characters, the whole course
                <?= e(number_format($limits['total'])) ?>, and at most <?= e($limits['lessons']) ?> lessons.
                Questions are written by an AI model from your text, so keep it to what you want quizzed on.
            </p>
<?php if ($editing === null): ?>
            <p class="hint">You can add pictures to the lessons after you create the course, from its Edit page.</p>
<?php endif; ?>
        </div>
        <div class="field">
            <label for="file">Or attach a file <span class="hint">(optional)</span></label>
            <input class="input" type="file" id="file" name="file" accept=".md,.markdown,.txt,text/markdown,text/plain">
            <p class="hint">
                A Markdown or plain text file (.md, .markdown or .txt, up to <?= e(number_format($limits['fileMb'])) ?> MB),
                written the same way as the text above. If you attach one, its text is used instead of the box<?= $editing === null ? '' : ' and replaces the course\'s current text' ?>.
            </p>
<?php if ($editing !== null): ?>
            <p class="hint">
                A lesson whose title you keep keeps its link. Renaming a lesson gives it a new link, and
                the stats saved in browsers for the old one no longer apply.
            </p>
<?php endif; ?>
        </div>
<?php if ($editing !== null): ?>
        <?php /* Inside the form, so nothing here has a name: lesson-images.js sends it on its own, and typed text isn't lost. */ ?>
        <fieldset class="field quiz-pictures" id="quiz-pictures" data-url="<?= e(url('/quiz/edit/' . $editing . '/images')) ?>"
            data-images="<?= e(json_encode($images, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)) ?>" hidden>
            <legend>Pictures</legend>
            <p class="hint"><a href="<?= e(url('/quiz/edit/' . $editing . '/pictures')) ?>">Find pictures automatically, or replace one</a>. Save your changes here first.</p>
            <ul class="quiz-picture-list" data-list></ul>
            <h2 class="quiz-picture-heading" data-heading>Add a picture</h2>
            <div data-new-only>
                <label for="picture-file">Picture</label>
                <input class="input" type="file" id="picture-file" accept="image/jpeg,image/png,image/webp,image/gif,image/avif">
                <p class="hint">JPEG, PNG, WebP, GIF or AVIF, up to <?= e(Modules\Quiz\CourseImages::MAX_BYTES / 1_000_000) ?> MB. Use pictures you made or are allowed to share.</p>
            </div>
            <label for="picture-alt">Description</label>
            <input class="input" type="text" id="picture-alt" maxlength="<?= e(Modules\Quiz\CourseImages::MAX_ALT) ?>">
            <p class="hint">What the picture shows, for people who can't see it. The AI that writes questions reads this too.</p>
            <label for="picture-caption">Caption <span class="hint">(optional, shown under the picture)</span></label>
            <input class="input" type="text" id="picture-caption" maxlength="<?= e(Modules\Quiz\CourseImages::MAX_CAPTION) ?>">
            <div class="quiz-picture-pair">
                <div>
                    <label for="picture-credit">Credit <span class="hint">(optional)</span></label>
                    <input class="input" type="text" id="picture-credit" maxlength="<?= e(Modules\Quiz\CourseImages::MAX_CREDIT) ?>" placeholder="Author, licence">
                </div>
                <div>
                    <label for="picture-source">Link to the source <span class="hint">(optional)</span></label>
                    <input class="input" type="url" id="picture-source" maxlength="<?= e(Modules\Quiz\CourseImages::MAX_SOURCE) ?>" placeholder="https://">
                </div>
            </div>
            <div data-new-only>
                <label for="picture-place">Where it goes</label>
                <select class="input" id="picture-place"></select>
            </div>
            <p class="quiz-picture-actions">
                <button type="button" class="btn btn-secondary btn-sm" data-submit>Add picture</button>
                <button type="button" class="btn btn-secondary btn-sm" data-cancel hidden>Cancel</button>
                <span class="hint" data-status role="status"></span>
            </p>
        </fieldset>
        <noscript><p class="hint">Adding pictures needs JavaScript.</p></noscript>
<?php endif; ?>
<?php if ($editing === null): ?>
        <fieldset class="field quiz-visibility">
            <legend>Who can open it</legend>
            <label>
                <input type="radio" name="visibility" value="private"<?= $values['visibility'] === 'private' ? ' checked' : '' ?>>
                <strong>Private</strong>: only you, when you're signed in.
            </label>
            <label>
                <input type="radio" name="visibility" value="public"<?= $values['visibility'] === 'public' ? ' checked' : '' ?>>
                <strong>Public</strong>: anyone can read it and take its quizzes, and it is shown on the public course list. You can change this later.
            </label>
        </fieldset>
<?php endif; ?>
        <button type="submit" class="btn"><?= $editing === null ? 'Create course' : 'Save changes' ?></button>
<?php if ($editing !== null): ?>
        <a class="btn btn-secondary" href="<?= e(url('/quiz/' . $editing)) ?>">Cancel</a>
<?php endif; ?>
    </form>
</div>
