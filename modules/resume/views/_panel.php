<?php

declare(strict_types=1);

use Modules\Resume\Content;

/** One resume version's panel. Vars: $resume (it|dev), $active (bool). */
$skills = Content::skills($resume);
// Shown highest rating first by default (ties keep their data order); data-i keeps the original index.
uasort($skills, static fn (array $a, array $b): int => $b['rating'] <=> $a['rating']);
$experience = Content::experience($resume);
$profile = Content::profile($resume);
?>
    <div class="resume-panel" role="tabpanel" id="resume-<?= $resume ?>" aria-labelledby="tab-<?= $resume ?>"<?= $active ? '' : ' hidden' ?>>
    <?php if ($profile['summary'] !== '') : ?>
    <div class="card resume-block" id="summary-<?= $resume ?>">
        <div class="resume-head"><h2><?= e($profile['summary_title'] ?? 'Summary') ?></h2></div>
        <p><?= e($profile['summary']) ?></p>
    </div>
    <?php endif; ?>

    <div class="card resume-block" id="skills-<?= $resume ?>">
        <div class="resume-head">
            <h2>Skills</h2>
<div class="skill-filters" id="skills-filters-<?= $resume ?>" inert>
            <div class="filter-group">
                <button type="button" class="filter-sort" data-sort="rating" aria-pressed="true" title="Sort by rating">Rating</button>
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
                    <?php foreach (Content::skillValues('type', $resume) as $v) : ?>
                        <option value="<?= e($v) ?>"><?= e(ucfirst($v)) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-group">
                <button type="button" class="filter-sort" data-sort="category" aria-pressed="false" title="Sort by category">Category</button>
                <select data-filter="category" aria-label="Filter by category">
                    <option value="">Any</option>
                    <?php foreach (Content::skillValues('category', $resume) as $v) : ?>
                        <option value="<?= e($v) ?>"><?= e($v) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            </div>
            <button type="button" class="btn btn-ghost filter-toggle"  aria-expanded="false" aria-controls="skills-filters-<?= $resume ?>" aria-label="Filter skills" title="Filter skills">
                <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 5h18l-7 8v6l-4 2v-8z"/></svg>
            </button>
        </div>

        <div class="skill-body">
        <div class="skill-key" role="img" aria-label="Colour key: rating from 5 (top) to 1 (bottom)">
            <span class="skill-key-label">5</span>
            <span class="skill-key-bar"></span>
            <span class="skill-key-label">1</span>
        </div>
        <ul class="skill-list" >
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
        <p class="muted skill-empty"  hidden>No skills match those filters.</p>
    </div>

    <?php if (!empty($profile['performance'])) : ?>
    <div class="card resume-block" id="performance-<?= $resume ?>">
        <div class="resume-head"><h2>Performance Experience</h2></div>
        <?php foreach ($profile['performance'] as $g) : ?>
            <article class="job">
                <div class="job-row job-title">
                    <h3><?= e($g['title']) ?></h3>
                    <?php if (($g['dates'] ?? '') !== '') : ?><span class="job-dates"><?= e($g['dates']) ?></span><?php endif; ?>
                </div>
                <?php if (($g['role'] ?? '') !== '') : ?><div class="job-row job-meta muted"><span><?= e($g['role']) ?></span></div><?php endif; ?>
                <?php if (($g['note'] ?? '') !== '') : ?><p class="job-note"><?= e($g['note']) ?></p><?php endif; ?>
            </article>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <?php if (!empty($profile['repertoire'])) : ?>
    <div class="card resume-block" id="repertoire-<?= $resume ?>">
        <div class="resume-head"><h2><?= e($profile['repertoire_title'] ?? 'Repertoire') ?></h2></div>
        <ul class="resume-chips">
            <?php foreach ($profile['repertoire'] as $w) : ?><li class="chip"><?= e($w) ?></li><?php endforeach; ?>
        </ul>
    </div>
    <?php endif; ?>

    <?php if (!empty($profile['tours']) || !empty($profile['recordings'])) : ?>
    <div class="card resume-block" id="tours-<?= $resume ?>">
        <div class="resume-head"><h2>Tours &amp; Discography</h2></div>
        <?php foreach (['tours' => 'Recent Performance Tours', 'recordings' => 'Recorded Works'] as $k => $label) : ?>
            <?php if (!empty($profile[$k])) : ?>
                <h3><?= e($label) ?></h3>
                <ul class="job-duties">
                    <?php foreach ($profile[$k] as $line) : ?><li><?= e($line) ?></li><?php endforeach; ?>
                </ul>
            <?php endif; ?>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <?php if (!empty($profile['conductors'])) : ?>
    <div class="card resume-block" id="conductors-<?= $resume ?>">
        <div class="resume-head"><h2>Notable Conductors</h2></div>
        <ul class="resume-chips">
            <?php foreach ($profile['conductors'] as $n) : ?><li class="chip"><?= e($n) ?></li><?php endforeach; ?>
        </ul>
    </div>
    <?php endif; ?>

    <?php if (!empty($profile['ensembles'])) : ?>
    <div class="card resume-block" id="ensembles-<?= $resume ?>">
        <div class="resume-head"><h2>Ensemble Profiles</h2></div>
        <ul class="job-duties">
            <?php foreach ($profile['ensembles'] as $en) : ?><li><strong><?= e($en['title']) ?></strong>: <?= e($en['description']) ?></li><?php endforeach; ?>
        </ul>
    </div>
    <?php endif; ?>

    <div class="card resume-block" id="experience-<?= $resume ?>">
        <div class="resume-head"><h2><?= e($profile['experience_title'] ?? 'Work Experience') ?></h2></div>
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

    <?php if ($profile['projects']) : ?>
    <div class="card resume-block" id="projects-<?= $resume ?>">
        <div class="resume-head"><h2>Projects</h2></div>
        <?php foreach ($profile['projects'] as $pr) : ?>
            <article class="job" id="job-<?= e($pr['id']) ?>">
                <div class="job-row job-title">
                    <h3><?= e($pr['title']) ?></h3>
                    <span class="job-dates"><?= e(Content::month($pr['start'])) ?> – <?= e(Content::month($pr['end'] ?? null)) ?></span>
                </div>
                <div class="job-row job-meta muted"><span><?= e($pr['org']) ?></span></div>
                <ul class="job-duties">
                    <?php foreach ($pr['duties'] as $duty) : ?>
                        <li><?= e($duty) ?></li>
                    <?php endforeach; ?>
                </ul>
            </article>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <?php if ($profile['certifications']) : ?>
    <div class="card resume-block" id="certifications-<?= $resume ?>">
        <div class="resume-head"><h2>Certifications</h2></div>
        <?php foreach ($profile['certifications'] as $c) : ?>
            <article class="job">
                <div class="job-row job-title">
                    <h3><?= e($c['title']) ?></h3>
                    <span class="job-dates">Issued <?= e(Content::month($c['issued'])) ?><?= ($c['expires'] ?? '') !== '' ? ' · Expires ' . e($c['expires']) : '' ?></span>
                </div>
                <div class="job-row job-meta muted"><span><?= e($c['issuer']) ?></span></div>
                <?php if (($c['description'] ?? '') !== '') : ?><p class="job-note"><?= e($c['description']) ?></p><?php endif; ?>
                <?php if (($c['url'] ?? '') !== '') : ?><p class="job-note">Credential: <?= Content::linkify($c['url']) ?></p><?php endif; ?>
            </article>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <?php if ($profile['education']) : ?>
    <div class="card resume-block" id="education-<?= $resume ?>">
        <div class="resume-head"><h2>Education</h2></div>
        <?php foreach ($profile['education'] as $ed) : ?>
            <article class="job">
                <div class="job-row job-title">
                    <h3><?= e($ed['title']) ?></h3>
                    <span class="job-dates"><?= e(Content::month($ed['start'])) ?> – <?= e(Content::month($ed['end'] ?? null)) ?></span>
                </div>
                <div class="job-row job-meta muted">
                    <span><?= e($ed['school']) ?></span>
                    <span><?= e($ed['location']) ?></span>
                </div>
                <?php if (!empty($ed['notes'])) : ?>
                    <ul class="job-duties">
                        <?php foreach ($ed['notes'] as $note) : ?><li><?= e($note) ?></li><?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </article>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
    </div>
