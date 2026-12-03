<?php

declare(strict_types=1);

use Core\View;

$tab = $tab ?? 'it';
$tabs = ['it' => ['IT support', '/resume/it-support'], 'dev' => ['Developer', '/resume/developer'], 'music' => ['Music', '/resume/music']];
?>
<section class="resume">
    <div class="resume-top">
    <h1>Resume</h1>

    <div class="resume-tabs" role="tablist" aria-label="Resume version">
        <?php foreach ($tabs as $key => [$label, $path]) : ?>
            <a class="resume-tab<?= $key === $tab ? ' is-active' : '' ?>" role="tab" id="tab-<?= $key ?>" href="<?= e(url($path)) ?>" aria-selected="<?= $key === $tab ? 'true' : 'false' ?>" aria-controls="resume-<?= $key ?>" data-resume="<?= $key ?>"<?= $key === $tab ? '' : ' tabindex="-1"' ?>><?= e($label) ?></a>
        <?php endforeach; ?>
    </div>
    </div>

    <?= View::render('resume', '_panel', ['resume' => 'it', 'active' => $tab === 'it']) ?>
    <?= View::render('resume', '_panel', ['resume' => 'dev', 'active' => $tab === 'dev']) ?>
    <?= View::render('resume', '_panel', ['resume' => 'music', 'active' => $tab === 'music']) ?>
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
