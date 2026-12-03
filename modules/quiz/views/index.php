<?php
declare(strict_types=1);

/** @var list<array{name:string,filename:string,folder:string,description:string,sections:list<array<string,mixed>>}> $courses */
?>
<div class="quiz" id="quiz-picker" data-courses="<?= e((string) json_encode($courses)) ?>">
    <p class="eyebrow">Study</p>
    <h1>Infini Quiz</h1>
    <p class="lede">Choose a course and a lesson to be quizzed on it.</p>

    <section class="quiz-stats-panel" id="quizStats" aria-label="Your stats" hidden>
        <div class="quiz-stats" id="statsGrid"></div>
        <p class="muted quiz-stats-note">Saved in this browser only. <button class="quiz-link-button" id="statsReset" type="button">Reset stats</button></p>
    </section>

    <div class="field">
        <label for="courseSelect">Course</label>
        <select id="courseSelect" class="input quiz-select">
            <option value="">Select Course</option>
<?php foreach ($courses as $course): ?>
            <option value="<?= e($course['folder']) ?>"><?= e($course['name']) ?></option>
<?php endforeach; ?>
        </select>
    </div>

    <h3 id="sectionTitle"></h3>
    <ul id="sections"></ul>

    <section class="quiz-review" id="reviewList" aria-label="Flagged for review" hidden>
        <h2>Flagged for review</h2>
        <div id="reviewItems"></div>
    </section>
</div>
