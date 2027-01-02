<?php
declare(strict_types=1);

use Modules\Quiz\LessonText;

/**
 * @var list<array{course:string,courseTitle:string,lesson:string,title:string}> $bookmarks
 * @var list<array{courseTitle:string,title:string,url:?string,notes:list<array{id:int,part:string,body:string}>}> $notes by lesson
 */
?>
<div class="quiz">
    <p class="eyebrow">Infini Quiz</p>
    <h1 class="page-title">Bookmarks and notes</h1>
    <p class="muted">Only you can see these. <a href="<?= e(url('/quiz')) ?>">All courses</a></p>

    <h2>Bookmarks</h2>
    <?php if ($bookmarks === []): ?>
        <p class="muted">No bookmarks yet. Use "Bookmark" at the top of a lesson to keep it here.</p>
    <?php else: ?>
        <ul class="quiz-saved-list">
            <?php foreach ($bookmarks as $b): $base = '/quiz/' . $b['course'] . '/' . $b['lesson']; ?>
                <li>
                    <p><a href="<?= e(url($base . '/study')) ?>"><?= e($b['title']) ?></a><br><span class="muted"><?= e($b['courseTitle']) ?></span></p>
                    <form method="post" action="<?= e(url($base . '/bookmark')) ?>">
                        <?= csrf_field() ?>
                        <input type="hidden" name="on" value="0">
                        <input type="hidden" name="from" value="saved">
                        <button type="submit" class="btn btn-secondary btn-sm" aria-label="Remove bookmark: <?= e($b['title']) ?>">Remove</button>
                    </form>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>

    <h2>Notes</h2>
    <?php if ($notes === []): ?>
        <p class="muted">No notes yet. Use "Add a note" under any heading in a lesson.</p>
    <?php endif; ?>
    <?php foreach ($notes as $group): ?>
        <section class="quiz-saved-lesson">
            <h3><?php if ($group['url'] !== null): ?><a href="<?= e(url($group['url'])) ?>"><?= e($group['title']) ?></a><?php else: ?><?= e($group['title']) ?><?php endif; ?></h3>
            <p class="muted"><?= e($group['courseTitle']) ?><?= $group['url'] === null ? ' &middot; This lesson is no longer available.' : '' ?></p>
            <?php foreach ($group['notes'] as $note): ?>
                <div class="quiz-note">
                    <p class="quiz-note-part">
                        <?php $part = $note['part'] === '' ? 'Whole lesson' : $note['part']; ?>
                        <?php if ($group['url'] !== null): ?><a href="<?= e(url($group['url'] . '#' . LessonText::partId($note['part']))) ?>"><?= e($part) ?></a><?php else: ?><?= e($part) ?><?php endif; ?>
                    </p>
                    <p class="quiz-note-text"><?= e($note['body']) ?></p>
                    <details class="quiz-delete">
                        <summary>Delete this note</summary>
                        <form method="post" action="<?= e(url('/quiz/saved/notes/' . $note['id'] . '/delete')) ?>">
                            <?= csrf_field() ?>
                            <button type="submit" class="btn btn-danger btn-sm">Yes, delete it</button>
                        </form>
                    </details>
                </div>
            <?php endforeach; ?>
        </section>
    <?php endforeach; ?>
</div>
