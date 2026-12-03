<?php
declare(strict_types=1);

/**
 * @var array{showdown_id: int, list_id: int, room_code: string, status: string, list_name: string} $showdown
 * @var array{voter_id: int, voter_name: string, submitted: bool}|null $voter
 * @var bool $closed
 * @var list<string> $items
 * @var array|null $results
 * @var string $fileBase
 */
$code = $showdown['room_code'];
?>
<div class="showdown" id="showdown" data-mode="room"
     data-state="<?= $closed ? 'closed' : (($voter['submitted'] ?? false) ? 'waiting' : 'voting') ?>"
     data-file-base="<?= e($fileBase) ?>"
     data-status-url="<?= e(url('/tierlist/api/showdown/' . $code . '/status')) ?>"
     data-rank-url="<?= e(url('/tierlist/api/showdown/' . $code . '/rank')) ?>">
    <p class="eyebrow">Tier List Maker</p>
    <h1 class="page-title">Final Showdown</h1>
    <p class="muted"><?= e($showdown['list_name']) ?><?= $voter ? ' · voting as ' . e($voter['voter_name']) : '' ?></p>

<?php if ($closed): ?>
    <?php if ($results['top'] === []): ?>
        <p class="alert">This showdown has ended.</p>
    <?php else: ?>
        <?= \Core\View::render('tierlist', '_results', ['results' => $results, 'fileBase' => $fileBase]) ?>
    <?php endif; ?>
<?php else: ?>
    <section class="card" id="votePanel" <?= ($voter['submitted'] ?? false) ? 'hidden' : '' ?>>
        <p>Rank these from your favourite (top) to your least favourite (bottom), then submit.</p>
        <ol class="showdown-rank-list" id="rankList" data-items="<?= e(json_encode($items)) ?>"></ol>
        <p class="alert alert-error" id="voteError" hidden></p>
        <button type="button" class="btn" id="submitRankBtn">Submit ranking</button>
    </section>

    <section class="card" id="waitPanel" <?= ($voter['submitted'] ?? false) ? '' : 'hidden' ?>>
        <p><strong>Ranking submitted.</strong> Waiting for everyone else to finish&hellip;</p>
        <ul class="showdown-voters" id="voterList"></ul>
    </section>
<?php endif; ?>
</div>
