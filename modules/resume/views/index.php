<?php

declare(strict_types=1);

use Modules\Resume\Content;

$skills = Content::skills();
$experience = Content::experience();
$tab = $tab ?? 'it';
$tabs = ['it' => ['IT support', '/resume/it-support'], 'dev' => ['Developer', '/resume/developer'], 'music' => ['Music', '/resume/music']];
?>
<section class="resume">
    <div class="resume-top">
    <h1>Resume</h1>

    <?php /* Rough-in: the existing content is shown under "IT support" for now. */ ?>
    <div class="resume-tabs" role="tablist" aria-label="Resume version">
        <?php foreach ($tabs as $key => [$label, $path]) : ?>
            <a class="resume-tab<?= $key === $tab ? ' is-active' : '' ?>" role="tab" id="tab-<?= $key ?>" href="<?= e(url($path)) ?>" aria-selected="<?= $key === $tab ? 'true' : 'false' ?>" aria-controls="resume-<?= $key ?>" data-resume="<?= $key ?>"<?= $key === $tab ? '' : ' tabindex="-1"' ?>><?= e($label) ?></a>
        <?php endforeach; ?>
    </div>
    </div>

    <div class="resume-panel card resume-block resume-placeholder" role="tabpanel" id="resume-dev" aria-labelledby="tab-dev"<?= $tab === 'dev' ? '' : ' hidden' ?>>
        <p class="muted">Developer resume coming soon.</p>
    </div>
    <div class="resume-panel card resume-block resume-placeholder" role="tabpanel" id="resume-music" aria-labelledby="tab-music"<?= $tab === 'music' ? '' : ' hidden' ?>>
        <p class="muted">Music resume coming soon.</p>
    </div>

    <div class="resume-panel" role="tabpanel" id="resume-it" aria-labelledby="tab-it"<?= $tab === 'it' ? '' : ' hidden' ?>>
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
                        <option value="<?= $n ?>"><?= $n ?>+</option>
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

        <div class="skill-body">
        <div class="skill-key" role="img" aria-label="Colour key: rating from 5 (top) to 1 (bottom)">
            <span class="skill-key-label">5</span>
            <span class="skill-key-bar"></span>
            <span class="skill-key-label">1</span>
        </div>
        <ul class="skill-list" id="skill-list">
            <?php foreach ($skills as $i => $s) : ?>
                <li class="skill-item" data-i="<?= (int) $i ?>">
                    <button type="button" class="skill-pill"
                        data-title="<?= e($s['title']) ?>"
                        data-rating="<?= (int) $s['rating'] ?>"
                        data-type="<?= e($s['type']) ?>"
                        data-category="<?= e($s['category']) ?>"
                        data-description="<?= e($s['description']) ?>"
                        data-links="<?= e(json_encode(Content::skillLinks($s), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) ?>"><?= e($s['title']) ?></button>
                </li>
            <?php endforeach; ?>
        </ul>
        </div>
        <p class="muted skill-empty" id="skill-empty" hidden>No skills match those filters.</p>
    </div>

    <div class="card resume-block" id="experience">
        <div class="resume-head"><h2>Work Experience</h2></div>
        <?php foreach ($experience as $job) : ?>
            <article class="job" id="job-<?= e($job['id']) ?>">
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
    </div>
</section>

<div class="dialog-overlay" id="skill-dialog" hidden>
    <div class="dialog" role="dialog" aria-modal="true" aria-labelledby="skill-dialog-title">
        <div class="dialog-header">
            <h2 id="skill-dialog-title"></h2>
            <button type="button" class="dialog-close" data-close-dialog aria-label="Close">&times;</button>
        </div>
        <div class="skill-meta">
            <span class="chip" id="skill-dialog-rating"></span>
            <span class="chip" id="skill-dialog-type"></span>
            <span class="chip" id="skill-dialog-category"></span>
        </div>
        <p class="skill-desc" id="skill-dialog-desc" hidden></p>
        <section class="skill-sec" id="skill-dialog-jobs" hidden>
            <h3>Used in</h3>
            <ul class="skill-jobs"></ul>
        </section>
        <section class="skill-sec" id="skill-dialog-paras" hidden>
            <h3>In practice</h3>
            <ul class="skill-paras"></ul>
        </section>
        <section class="skill-sec" id="skill-dialog-keywords" hidden>
            <h3>Keywords</h3>
            <ul class="skill-kw"></ul>
        </section>
    </div>
</div>
