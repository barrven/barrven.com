<?php
declare(strict_types=1);

use Modules\Account\Auth;
use Modules\Quiz\StudyStore;

/**
 * @var array{course:string,courseTitle:string,section:string,sectionPosition:int,lesson:string,title:string,position:int,content:string,aiWritten:bool} $lesson
 * @var string $html the lesson text, from LessonText::html(), with withNotes() for a signed-in reader
 * @var bool|null $bookmarked null when signed out
 * @var array{position:int,slug:string,title:string}|null $previous
 * @var array{position:int,slug:string,title:string}|null $next
 * @var int $total lessons in the course
 */
$courseUrl = url('/quiz/' . $lesson['course']);
?>
<article class="quiz quiz-study" id="quiz-study" data-course="<?= e($lesson['course']) ?>" data-lesson="<?= e($lesson['lesson']) ?>"<?php if ($bookmarked !== null): ?> data-note-url="<?= e($courseUrl . '/' . $lesson['lesson'] . '/note') ?>" data-note-max="<?= StudyStore::MAX_NOTE ?>"<?php endif; ?>>
    <p class="eyebrow">Infini Quiz</p>
    <h1 class="page-title"><?= e($lesson['position']) ?>. <?= e($lesson['title']) ?></h1>
    <p class="muted">
        <?= e($lesson['courseTitle']) ?> &middot; Section <?= e($lesson['sectionPosition']) ?>: <?= e($lesson['section']) ?>
        &middot; Lesson <?= e($lesson['position']) ?> of <?= e($total) ?> &middot; <a href="<?= e($courseUrl) ?>">All lessons</a>
    </p>

    <?php if ($lesson['aiWritten']): ?>
        <p class="muted"><span class="quiz-badge">Written by AI</span> It can contain mistakes: check anything important.</p>
    <?php endif; ?>

    <?php if ($bookmarked === null): ?>
        <p class="muted"><a href="<?= e(url(Auth::loginUrl('/quiz/' . $lesson['course'] . '/' . $lesson['lesson'] . '/study'))) ?>">Log in</a> to bookmark this lesson or take notes on it.</p>
    <?php else: ?>
        <form class="btn-row quiz-bookmark" method="post" action="<?= e($courseUrl . '/' . $lesson['lesson'] . '/bookmark') ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="on" value="<?= $bookmarked ? '0' : '1' ?>">
            <button type="submit" class="btn btn-secondary btn-sm"><?= $bookmarked ? '&#9733; Bookmarked (remove)' : '&#9734; Bookmark' ?></button>
            <a href="<?= e(url('/quiz/saved')) ?>">Your bookmarks and notes</a>
        </form>
    <?php endif; ?>

    <div class="prose quiz-study-text"><?= $html /* LessonText: Core\Markdown escapes all source text */ ?></div>

    <p class="btn-row quiz-study-actions">
        <a class="btn" href="<?= e($courseUrl . '/' . $lesson['lesson']) ?>">Quiz me on this</a>
        <button class="btn btn-secondary" type="button" data-mark-read aria-pressed="false" hidden>Mark as read</button>
    </p>

    <nav class="quiz-study-nav" aria-label="Lessons">
        <?php if ($previous !== null): ?>
            <a class="card" rel="prev" href="<?= e($courseUrl . '/' . $previous['slug'] . '/study') ?>"><span class="muted">&larr; Previous</span><br><?= e($previous['title']) ?></a>
        <?php endif; ?>
        <?php if ($next !== null): ?>
            <a class="card quiz-study-next" rel="next" href="<?= e($courseUrl . '/' . $next['slug'] . '/study') ?>"><span class="muted">Next &rarr;</span><br><?= e($next['title']) ?></a>
        <?php endif; ?>
    </nav>
</article>
