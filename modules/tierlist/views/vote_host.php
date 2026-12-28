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
<div class="showdown vote-host" id="tierVote" data-mode="host"
     data-api-base="<?= e(url('/tierlist/api/lists/' . $listId . '/vote')) ?>"
     data-list-url="<?= e(url('/tierlist/lists/' . $listId)) ?>"
     data-room-base="<?= e(url('/tierlist/vote/' . $code)) ?>"
     data-status-url="<?= e(url('/tierlist/api/vote/' . $code . '/status')) ?>"
     data-vote-url="<?= e(url('/tierlist/api/vote/' . $code)) ?>"
     data-items="<?= e(json_encode($items)) ?>">
    <p class="eyebrow">Tier List Maker</p>
    <div class="tierlist-toolbar">
        <div>
            <h1 class="page-title">Group vote</h1>
            <p class="muted"><?= e($list['list_name']) ?>: editing is locked until this ends.</p>
        </div>
        <div class="btn-row">
            <?php if (!$isVoter): ?>
                <a class="btn btn-secondary btn-sm" href="<?= e(url('/tierlist/join?code=' . $code)) ?>">Vote too</a>
            <?php endif; ?>
            <button type="button" class="btn btn-sm silver-shimmer" id="startBtn" disabled hidden>Start voting</button>
            <button type="button" class="btn btn-sm" id="finishBtn" disabled hidden>Finish and place items</button>
            <button type="button" class="btn btn-danger btn-sm" id="cancelBtn">Cancel vote</button>
        </div>
    </div>

    <p class="alert alert-error" id="voteError" role="alert" hidden></p>

    <div class="vote-host-grid" id="voteGrid">
        <section class="card vote-host-stage" id="voteStage" aria-label="Item on show" hidden>
            <?= \Core\View::render('tierlist', '_vote_stage', ['canVote' => $isVoter]) ?>
            <div class="vote-nav">
                <button type="button" class="btn btn-secondary btn-sm" id="prevItemBtn">Previous</button>
                <button type="button" class="btn btn-secondary btn-sm" id="lockBtn">Lock votes and move on</button>
                <button type="button" class="btn btn-sm" id="reopenBtn" hidden>Reopen votes</button>
                <button type="button" class="btn btn-secondary btn-sm" id="nextItemBtn">Next</button>
            </div>
            <div class="vote-strip" id="voteStrip" role="group" aria-label="All items"></div>
        </section>

        <section class="card vote-host-voters">
            <h2 class="showdown-heading">In the room</h2>
            <p class="vote-waiting" id="voteWaiting" aria-live="polite"></p>
            <ul class="vote-voters" id="voterList"><li class="muted">Nobody has joined yet.</li></ul>
        </section>

        <?= \Core\View::render('tierlist', '_room_code', [
            'code' => $code,
            'state' => 'Room open.',
            'note' => 'People can join at any time, even after voting starts.',
        ]) ?>
    </div>
</div>
