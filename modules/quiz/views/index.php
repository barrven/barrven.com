<?php
declare(strict_types=1);

/** @var list<array{name:string,filename:string,folder:string,description:string,sections:list<array<string,mixed>>}> $courses */
?>
<div class="quiz" id="quiz-picker" data-courses="<?= e((string) json_encode($courses)) ?>">
    <p class="eyebrow">Study</p>
    <h1>Infini Quiz</h1>
    <p class="lede">Choose a course and a lesson to be quizzed on it.</p>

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
</div>
