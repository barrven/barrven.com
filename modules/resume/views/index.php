<?php

declare(strict_types=1);

use Modules\Resume\Content;

$skills = Content::skills();
$experience = Content::experience();
?>
<section class="resume">
    <h1>Resume</h1>

    <div class="card resume-block" id="skills">
        <div class="resume-head">
            <h2>Skills</h2>
<div class="skill-filters" id="skills-filters" inert>
            <div class="filter-group">
                <button type="button" class="filter-sort" data-sort="rating" aria-pressed="false" title="Sort by rating">Rating</button>
                <select data-filter="rating" aria-label="Filter by rating">
                    <option value="">Any</option>
                    <option value="5">5</option>
                    <?php foreach ([4, 3, 2, 1] as $n) : ?>
                        <option value="<?= $n ?>"><?= $n ?> &amp; up</option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-group">
                <button type="button" class="filter-sort" data-sort="type" aria-pressed="false" title="Sort by type">Type</button>
                <select data-filter="type" aria-label="Filter by type">
                    <option value="">Any</option>
                    <?php foreach (Content::skillValues('type') as $v) : ?>
                        <option value="<?= e($v) ?>"><?= e(ucfirst($v)) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-group">
                <button type="button" class="filter-sort" data-sort="category" aria-pressed="false" title="Sort by category">Category</button>
                <select data-filter="category" aria-label="Filter by category">
                    <option value="">Any</option>
                    <?php foreach (Content::skillValues('category') as $v) : ?>
                        <option value="<?= e($v) ?>"><?= e($v) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            </div>
            <button type="button" class="btn btn-ghost filter-toggle" id="skills-filter-toggle" aria-expanded="false" aria-controls="skills-filters" aria-label="Filter skills" title="Filter skills">
                <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 5h18l-7 8v6l-4 2v-8z"/></svg>
            </button>
        </div>

        <ul class="skill-list" id="skill-list">
            <?php foreach ($skills as $i => $s) : ?>
                <li class="skill-item" data-i="<?= (int) $i ?>">
                    <button type="button" class="skill-pill"
                        data-title="<?= e($s['title']) ?>"
                        data-rating="<?= (int) $s['rating'] ?>"
                        data-type="<?= e($s['type']) ?>"
                        data-category="<?= e($s['category']) ?>"
                        data-description="<?= e($s['description']) ?>"><?= e($s['title']) ?></button>
                </li>
            <?php endforeach; ?>
        </ul>
        <p class="muted skill-empty" id="skill-empty" hidden>No skills match those filters.</p>
    </div>

    <div class="card resume-block" id="experience">
        <div class="resume-head"><h2>Work Experience</h2></div>
        <?php foreach ($experience as $job) : ?>
            <article class="job">
                <div class="job-row job-title">
                    <h3><?= e($job['title']) ?></h3>
                    <span class="job-dates"><?= e(Content::month($job['start'])) ?> – <?= e(Content::month($job['end'] ?? null)) ?></span>
                </div>
                <div class="job-row job-meta muted">
                    <span><?= e($job['company']) ?></span>
                    <span><?= e($job['location']) ?></span>
                </div>
                <?php if (($job['description'] ?? '') !== '') : ?>
                    <p class="job-note"><?= Content::linkify($job['description']) ?></p>
                <?php endif; ?>
                <ul class="job-duties">
                    <?php foreach ($job['duties'] as $duty) : ?>
                        <li><?= e($duty) ?></li>
                    <?php endforeach; ?>
                </ul>
            </article>
        <?php endforeach; ?>
    </div>
</section>

<div class="dialog-overlay" id="skill-dialog" hidden>
    <div class="dialog" role="dialog" aria-modal="true" aria-labelledby="skill-dialog-title">
        <div class="dialog-header">
            <h2 id="skill-dialog-title"></h2>
            <button type="button" class="dialog-close" data-close-dialog aria-label="Close">&times;</button>
        </div>
        <p class="skill-desc muted" id="skill-dialog-desc" hidden></p>
        <table class="skill-table">
            <tr><th scope="row">Rating (1-5)</th><td id="skill-dialog-rating"></td></tr>
            <tr><th scope="row">Skill (hard/soft)</th><td id="skill-dialog-type"></td></tr>
            <tr><th scope="row">Category</th><td id="skill-dialog-category"></td></tr>
        </table>
    </div>
</div>
