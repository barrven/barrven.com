<?php
declare(strict_types=1);

/** @var array{slug:string,title:string,description:string,sections:list<array{position:int,title:string,description:string,lessons:list<array{position:int,slug:string,title:string}>}>} $course */
?>
<div class="quiz" id="quiz-course">
    <p class="eyebrow">Infini Quiz</p>
    <h1 class="page-title"><?= e($course['title']) ?></h1>
    <?php if ($course['description'] !== ''): ?>
        <p class="lede"><?= e($course['description']) ?></p>
    <?php endif; ?>
    <p class="muted"><a href="<?= e(url('/quiz')) ?>">All courses</a></p>

    <h2 class="quiz-sections-title">Sections</h2>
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
                            <li>
                                <a class="ss-button" href="<?= e(url('/quiz/' . $course['slug'] . '/' . $lesson['slug'])) ?>" target="_blank" rel="noopener">
                                    <span><?= e($lesson['position']) ?>. <?= e($lesson['title']) ?></span>
                                    <span class="icon" aria-hidden="true">&rarr;</span>
                                </a>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </details>
            </li>
        <?php endforeach; ?>
    </ul>
</div>
