<?php
declare(strict_types=1);

use Modules\Quiz\CourseWriter;

/**
 * @var array{topic:string,level:string,size:string} $values
 * @var string|null $error
 * @var list<array{id:int,topic:string,title:string,lessons:int,written:int}> $drafts
 * @var bool $available
 */
?>
<div class="quiz" id="quiz-generate">
    <p class="eyebrow">Infini Quiz</p>
    <h1 class="page-title">Generate a course</h1>
    <p class="lede">Say what you want to learn. An AI plans the course, you adjust the plan, and then it writes the lessons.</p>
    <p class="muted"><a href="<?= e(url('/quiz')) ?>">All courses</a> &middot; <a href="<?= e(url('/quiz/new')) ?>">Use my own text instead</a></p>

    <?php if ($error !== null): ?>
        <p class="alert alert-error" role="alert"><?= e($error) ?></p>
    <?php elseif (!$available): ?>
        <p class="alert">Course writing is not set up on this site.</p>
    <?php endif; ?>

    <form method="post" action="<?= e(url('/quiz/generate')) ?>" class="quiz-new-form">
        <?= csrf_field() ?>
        <div class="field">
            <label for="topic">What should it teach?</label>
            <textarea class="input" id="topic" name="topic" rows="3" maxlength="<?= CourseWriter::MAX_TOPIC ?>" required autofocus
                      placeholder="For example: how the immune system works, for a first-year nursing student"><?= e($values['topic']) ?></textarea>
            <p class="hint">The topic is sent to an AI provider, so leave out anything private.</p>
        </div>
        <div class="field">
            <label for="level">Level</label>
            <select class="input" id="level" name="level">
                <?php foreach (CourseWriter::LEVELS as $value => $label): ?>
                    <option value="<?= e($value) ?>"<?= $values['level'] === $value ? ' selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="field">
            <label for="size">Length</label>
            <select class="input" id="size" name="size">
                <?php foreach (CourseWriter::SIZES as $value => $count): ?>
                    <option value="<?= e($value) ?>"<?= $values['size'] === $value ? ' selected' : '' ?>><?= e(ucfirst($value)) ?>: about <?= $count ?> lessons</option>
                <?php endforeach; ?>
            </select>
        </div>
        <button type="submit" class="btn"<?= $available ? '' : ' disabled' ?>>Plan the course</button>
    </form>

    <?php if ($drafts !== []): ?>
        <h2>Unfinished courses</h2>
        <ul class="quiz-draft-list">
            <?php foreach ($drafts as $draft): ?>
                <li>
                    <a href="<?= e(url('/quiz/generate/' . $draft['id'])) ?>"><?= e($draft['title'] !== '' ? $draft['title'] : $draft['topic']) ?></a>
                    <span class="muted"><?= $draft['lessons'] === 0 ? 'planning' : e($draft['written'] . ' of ' . $draft['lessons'] . ' lessons written') ?></span>
                </li>
            <?php endforeach; ?>
        </ul>
        <p class="hint">An unfinished course is deleted after 30 days without changes.</p>
    <?php endif; ?>
</div>
