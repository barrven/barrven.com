<?php
declare(strict_types=1);

/** @var list<array{slug:string,title:string,description:string,sections:int,lessons:int}> $courses */
?>
<div class="quiz" id="quiz-home">
    <p class="eyebrow">Study</p>
    <h1>Infini Quiz</h1>
    <p class="lede">Choose a course, then a lesson to be quizzed on it.</p>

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
</div>
