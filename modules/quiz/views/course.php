<?php
declare(strict_types=1);

/**
 * @var array{bookmarks:array<string,true>,notes:array<string,int>}|null $saved  the signed-in reader's bookmarks and notes here
 * @var string $shareUrl  the course's full address, for the owner to share
 * @var array{slug:string,title:string,description:string,visibility:string,owned:bool,readable:bool,sections:list<array{position:int,title:string,description:string,lessons:list<array{position:int,slug:string,title:string}>}>} $course
 */
?>
<div class="quiz" id="quiz-course" data-course="<?= e($course['slug']) ?>">
    <p class="eyebrow">Infini Quiz</p>
    <h1 class="page-title"><?= e($course['title']) ?></h1>
    <?php if ($course['description'] !== ''): ?>
        <p class="lede"><?= e($course['description']) ?></p>
    <?php endif; ?>
    <?php if ($course['aiWritten']): ?>
        <p class="muted"><span class="quiz-badge">Written by AI</span> It can contain mistakes: check anything important.</p>
    <?php endif; ?>
    <p class="muted"><a href="<?= e(url('/quiz')) ?>">All courses</a></p>

<?php if ($course['owned']): ?>
    <section class="quiz-owner" aria-label="Manage this course">
        <p class="quiz-owner-row"><a class="btn btn-secondary" href="<?= e(url('/quiz/edit/' . $course['slug'])) ?>">Edit title, description and text</a>
            <a class="btn btn-secondary" href="<?= e(url('/quiz/edit/' . $course['slug'] . '/pictures')) ?>">Pictures</a></p>
        <form method="post" action="<?= e(url('/quiz/' . $course['slug'] . '/visibility')) ?>" class="quiz-owner-row">
            <?= csrf_field() ?>
            <label for="visibility">Who can open it</label>
            <select class="input" id="visibility" name="visibility">
                <option value="private"<?= $course['visibility'] === 'private' ? ' selected' : '' ?>>Private: only you</option>
                <option value="public"<?= $course['visibility'] === 'public' ? ' selected' : '' ?>>Public: anyone with the link</option>
            </select>
            <button type="submit" class="btn btn-secondary">Save</button>
        </form>
        <?php if ($course['visibility'] === 'public'): ?>
            <div class="field">
                <label for="shareUrl">Link to share</label>
                <input class="input" type="text" id="shareUrl" value="<?= e($shareUrl) ?>" readonly>
                <p class="hint">Anyone with this link can read its lessons and take quizzes on them. It is also on the public course list.</p>
            </div>
        <?php endif; ?>
        <details class="quiz-delete">
            <summary>Delete this course</summary>
            <form method="post" action="<?= e(url('/quiz/' . $course['slug'] . '/delete')) ?>">
                <?= csrf_field() ?>
                <p>This deletes the course and its lessons for good, and its link stops working.</p>
                <button type="submit" class="btn btn-danger">Yes, delete it</button>
            </form>
        </details>
    </section>
<?php endif; ?>

    <section class="quiz-stats-panel" id="quizStats" aria-label="Your stats for this course" hidden>
        <div class="quiz-stats" id="statsGrid"></div>
        <p class="muted quiz-stats-note">
            Saved in this browser only, except thumbs and review flags, which are also
            <a href="<?= e(url('/privacy#quiz')) ?>">counted with the question</a>.
            <button class="quiz-link-button" id="statsReset" type="button">Reset stats</button>
        </p>
    </section>

    <h2 class="quiz-sections-title">Sections</h2>
    <?php if ($course['readable']): ?>
        <p class="muted">Open a lesson to read it, or go straight to its quiz. <span data-read-count hidden></span>
            <?php if ($saved !== null): ?><a href="<?= e(url('/quiz/saved')) ?>">Your bookmarks and notes</a><?php endif; ?></p>
    <?php endif; ?>
    <ul class="quiz-sections">
        <?php foreach ($course['sections'] as $section): ?>
            <li class="section-item">
                <details>
                    <summary class="section-button">
                        <span>Section <?= e($section['position']) ?>: <?= e($section['title']) ?></span>
                        <span class="icon" aria-hidden="true">&#9662;</span>
                    </summary>
                    <ul class="section-lessons">
                        <?php foreach ($section['lessons'] as $lesson): ?>
                        <?php if ($course['readable']): ?>
                            <li class="quiz-lesson-row">
                                <a class="ss-button" href="<?= e(url('/quiz/' . $course['slug'] . '/' . $lesson['slug'] . '/study')) ?>" data-study-lesson="<?= e($lesson['slug']) ?>">
                                    <span><?= e($lesson['position']) ?>. <?= e($lesson['title']) ?></span>
                                    <span class="quiz-lesson-marks">
                                        <?php if (isset($saved['bookmarks'][$lesson['slug']])): ?><span class="quiz-saved-mark">&#9733; Bookmarked</span><?php endif; ?>
                                        <?php if (($n = $saved['notes'][$lesson['slug']] ?? 0) > 0): ?><span class="quiz-saved-mark"><?= $n ?> <?= $n === 1 ? 'note' : 'notes' ?></span><?php endif; ?>
                                        <span class="quiz-read-mark" data-read-mark hidden>&#10003; Read</span>
                                    </span>
                                </a>
                                <a class="btn btn-secondary quiz-row-quiz" href="<?= e(url('/quiz/' . $course['slug'] . '/' . $lesson['slug'])) ?>" target="_blank" rel="noopener" aria-label="Quiz: <?= e($lesson['title']) ?>">Quiz</a>
                            </li>
                        <?php else: ?>
                            <li>
                                <a class="ss-button" href="<?= e(url('/quiz/' . $course['slug'] . '/' . $lesson['slug'])) ?>" target="_blank" rel="noopener">
                                    <span><?= e($lesson['position']) ?>. <?= e($lesson['title']) ?></span>
                                    <span class="icon" aria-hidden="true">&rarr;</span>
                                </a>
                            </li>
                        <?php endif; ?>
                        <?php endforeach; ?>
                    </ul>
                </details>
            </li>
        <?php endforeach; ?>
    </ul>

    <section class="quiz-review" id="reviewList" aria-label="Flagged for review" hidden>
        <h2>Flagged for review</h2>
        <div id="reviewItems"></div>
    </section>
</div>
