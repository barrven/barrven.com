<?php
declare(strict_types=1);

/**
 * @var array{list_id: int, list_name: string} $list
 * @var string $code
 * @var bool $isVoter  this browser has joined as a voter
 * @var list<string> $items  file names being voted on
 */
$listId = (int) $list['list_id'];
?>
<div class="showdown" id="tierVote" data-mode="host"
     data-api-base="<?= e(url('/tierlist/api/lists/' . $listId . '/vote')) ?>"
     data-list-url="<?= e(url('/tierlist/lists/' . $listId)) ?>"
     data-room-url="<?= e(url('/tierlist/vote/' . $code)) ?>"
     data-status-url="<?= e(url('/tierlist/api/vote/' . $code . '/status')) ?>">
    <p class="eyebrow">Tier List Maker</p>
    <div class="tierlist-toolbar">
        <div>
            <h1 class="page-title">Group vote</h1>
            <p class="muted"><?= e($list['list_name']) ?>: editing is locked until this ends.</p>
        </div>
        <div class="btn-row">
            <a class="btn btn-secondary btn-sm" href="<?= e(url($isVoter ? '/tierlist/vote/' . $code : '/tierlist/join?code=' . $code)) ?>"><?= $isVoter ? 'Go to my votes' : 'Vote too' ?></a>
            <button type="button" class="btn btn-sm" id="finishBtn" disabled>Finish and place items</button>
            <button type="button" class="btn btn-danger btn-sm" id="cancelBtn">Cancel vote</button>
        </div>
    </div>

    <?= \Core\View::render('tierlist', '_room_code', [
        'code' => $code,
        'state' => 'Voting is open.',
        'note' => 'People can join and vote at any time until you finish. Each item goes to the tier with the most votes.',
    ]) ?>

    <p class="alert alert-error" id="hostError" role="alert" hidden></p>

    <div class="showdown-columns">
        <section class="card">
            <h2 class="showdown-heading">Voters</h2>
            <ul class="vote-voters" id="voterList"><li class="muted">Nobody has joined yet.</li></ul>
        </section>
        <section class="card">
            <h2 class="showdown-heading">Voting on <?= count($items) ?> <?= count($items) === 1 ? 'item' : 'items' ?></h2>
            <p class="vote-coverage" id="voteCoverage" aria-live="polite"></p>
            <div class="showdown-items" data-lightbox-group>
                <?php foreach ($items as $name): ?>
                    <?= \Core\View::render('tierlist', '_vote_media', ['code' => $code, 'name' => $name]) ?>
                <?php endforeach; ?>
            </div>
        </section>
    </div>
</div>
