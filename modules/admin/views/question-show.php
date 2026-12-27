<?php
declare(strict_types=1);

/**
 * @var array<string, mixed>       $question
 * @var array<string, int>         $votes
 * @var array<string, int>|null    $groupVotes totals with its rewordings, null when it has none
 * @var list<array<string, mixed>> $neighbours
 * @var list<array<string, mixed>> $comments
 * @var string                     $done
 */
$tally = static fn (array $v): string => '👍 ' . $v['up'] . ' · 👎 ' . $v['down'] . ' · ⚑ ' . $v['flagged'];
$kinds = ['same' => 'Same question, reworded', 'related' => 'Related questions'];
$sources = ['words' => 'matched by wording', 'model' => 'matched by meaning', 'group' => 'through another rewording'];
?>
<section class="admin-dashboard">
    <div class="admin-toolbar">
        <div>
            <p class="eyebrow"><a href="<?= e(url('/admin/questions')) ?>">← Quiz questions</a></p>
            <h1 class="page-title">Question #<?= $question['id'] ?></h1>
        </div>
        <?= Core\View::render('admin', '_nav', ['active' => 'questions']) ?>
    </div>

    <?php if ($done === 'deleted'): ?>
        <div class="alert alert-success" role="status">Comment deleted.</div>
    <?php endif; ?>

    <div class="card admin-question">
        <h2><?= e($question['text']) ?></h2>
        <ol class="admin-options">
            <?php foreach ($question['options'] as $option): ?>
                <li<?= $option['id'] === $question['correct'] ? ' class="is-correct"' : '' ?>><?= e($option['optionText']) ?><?= $option['id'] === $question['correct'] ? ' ✓' : '' ?></li>
            <?php endforeach; ?>
        </ol>
        <p><?= e($question['explanation']) ?></p>
        <p><strong><?= e($tally($votes)) ?></strong><?php if ($groupVotes !== null): ?> <span class="muted">(with its rewordings: <?= e($tally($groupVotes)) ?>)</span><?php endif; ?></p>
        <p class="muted">
            <a href="<?= e(url('/quiz/' . $question['course'])) ?>"><?= e($question['course_title']) ?></a> · <?= e($question['lesson_title']) ?>.
            Served <?= e(number_format($question['times_served'])) ?> <?= $question['times_served'] === 1 ? 'time' : 'times' ?>, first <?= e(date('Y-m-d H:i', $question['first_served_at'])) ?>, last <?= e(date('Y-m-d H:i', $question['last_served_at'])) ?>.
        </p>
    </div>

    <div class="card admin-question">
        <h2>Comments</h2>
        <?php if ($comments === []): ?><p class="muted">None.</p><?php endif; ?>
        <?php foreach ($comments as $c): ?>
            <div class="admin-comment">
                <p class="muted"><strong><?= e($c['username']) ?></strong> · <?= e(date('Y-m-d H:i', $c['created_at'])) ?></p>
                <p class="admin-comment-text"><?= e($c['body']) ?></p>
                <form method="post" action="<?= e(url('/admin/questions/' . $question['id'] . '/comments/' . $c['id'] . '/delete')) ?>">
                    <?= csrf_field() ?>
                    <button type="submit" class="btn btn-secondary btn-sm">Delete</button>
                </form>
            </div>
        <?php endforeach; ?>
    </div>

    <?php foreach ($kinds as $kind => $heading): ?>
        <?php $linked = array_filter($neighbours, static fn (array $n): bool => $n['kind'] === $kind); ?>
        <?php if ($linked !== []): ?>
            <div class="card admin-question">
                <h2><?= e($heading) ?></h2>
                <ul>
                    <?php foreach ($linked as $n): ?>
                        <li><a href="<?= e(url('/admin/questions/' . $n['id'])) ?>"><?= e($n['text']) ?></a>
                            <span class="muted">Answer: <?= e($n['answer']) ?> (<?= e($sources[$n['source']]) ?>)</span></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>
    <?php endforeach; ?>
    <?php if (!$question['compared']): ?>
        <p class="muted">This question has only been matched by its wording so far, not by its meaning.</p>
    <?php endif; ?>
</section>
