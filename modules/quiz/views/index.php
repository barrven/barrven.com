<?php
declare(strict_types=1);

/** @var list<array{slug:string,title:string,description:string,sections:int,lessons:int}> $courses */
?>
<div class="quiz" id="quiz-home">
    <p class="eyebrow">Study</p>
    <h1>Infini Quiz</h1>
    <p class="lede">Choose a course, then a lesson to be quizzed on it.</p>

    <section class="quiz-stats-panel" id="quizStats" aria-label="Your stats" hidden>
        <div class="quiz-stats" id="statsGrid"></div>
        <p class="muted quiz-stats-note">Saved in this browser only. <button class="quiz-link-button" id="statsReset" type="button">Reset stats</button></p>
    </section>

    <?php if ($courses === []): ?>
        <p class="muted">No courses yet.</p>
    <?php else: ?>
        <div class="card-grid quiz-courses">
            <?php foreach ($courses as $course): ?>
                <div class="card">
                    <h3><?= e($course['title']) ?></h3>
                    <?php if ($course['description'] !== ''): ?>
                        <p><?= e($course['description']) ?></p>
                    <?php endif; ?>
                    <p class="quiz-course-count"><?= e($course['sections']) ?> sections &middot; <?= e($course['lessons']) ?> lessons</p>
                    <a href="<?= e(url('/quiz/' . $course['slug'])) ?>" class="card-link">Open course &rarr;</a>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <section class="quiz-review" id="reviewList" aria-label="Flagged for review" hidden>
        <h2>Flagged for review</h2>
        <div id="reviewItems"></div>
    </section>
</div>
