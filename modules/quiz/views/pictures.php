<?php
declare(strict_types=1);

use Modules\Quiz\Commons;
use Modules\Quiz\CourseImages;

/**
 * @var array<string,mixed> $course from CourseStore::course()
 * @var bool $available whether automatic pictures are set up
 * @var array{lessons:list<array<string,mixed>>,images:list<array<string,mixed>>,start:bool} $data for pictures.js
 */
$base = url('/quiz/edit/' . $course['slug']);
?>
<div class="quiz" id="quiz-pictures-page" data-base="<?= e($base) ?>" data-read="<?= e(url('/quiz/' . $course['slug'])) ?>"
     data-pictures="<?= e(json_encode($data, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)) ?>">
    <p class="eyebrow">Infini Quiz</p>
    <h1 class="page-title">Pictures</h1>
    <p class="muted"><?= e($course['title']) ?> &middot; <a href="<?= e(url('/quiz/' . $course['slug'])) ?>">Back to the course</a> &middot; <a href="<?= e($base) ?>">Edit the text or upload a picture</a></p>
    <noscript><p class="alert">This page needs JavaScript.</p></noscript>

    <section aria-label="Add images automatically" data-auto hidden>
<?php if ($available): ?>
        <p>An AI reads each lesson without pictures and looks on Wikimedia Commons for up to two that help explain it.
            It picks by their descriptions and can choose badly, so look through what it adds.</p>
        <p class="btn-row">
            <button type="button" class="btn" data-start>Add images</button>
            <button type="button" class="btn btn-secondary" data-stop hidden>Stop</button>
        </p>
        <p class="quiz-write-status" data-status role="status"></p>
        <div class="progress-bar quiz-write-bar" data-progress role="progressbar" aria-label="Progress" aria-valuemin="0" aria-valuemax="100" hidden><div class="progress"></div></div>
<?php else: ?>
        <p class="muted">Finding pictures automatically is not set up on this site.</p>
<?php endif; ?>
    </section>

    <div data-lessons></div>

    <template data-replace>
        <div class="quiz-replace">
            <form data-search>
                <label>Find another on Wikimedia Commons
                    <input class="input" type="search" maxlength="<?= Commons::MAX_QUERY ?>"></label>
                <button type="submit" class="btn btn-secondary btn-sm">Search</button>
            </form>
            <ul class="quiz-replace-results" data-results></ul>
            <form data-upload>
                <label>Or use your own picture
                    <input class="input" type="file" accept="image/jpeg,image/png,image/webp,image/gif,image/avif"></label>
                <label>What it shows
                    <input class="input" type="text" maxlength="<?= CourseImages::MAX_ALT ?>"></label>
                <button type="submit" class="btn btn-secondary btn-sm">Use this picture</button>
            </form>
        </div>
    </template>
</div>
