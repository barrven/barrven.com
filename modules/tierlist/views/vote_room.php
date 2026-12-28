<?php
declare(strict_types=1);

/**
 * A voter's page. vote.js shows one item at a time and fills in the strip.
 *
 * @var array{room_code: string, list_name: string} $room
 * @var array{voter_id: int, voter_name: string} $voter
 * @var list<array{name: string, answered: bool, tier: string|null}> $items  with this voter's answers so far
 * @var string|null $hostUrl  the host page, for the list's owner
 */
$code = $room['room_code'];
?>
<div class="vote-room" id="tierVote" data-mode="room"
     data-room-base="<?= e(url('/tierlist/vote/' . $code)) ?>"
     data-status-url="<?= e(url('/tierlist/api/vote/' . $code . '/status')) ?>"
     data-vote-url="<?= e(url('/tierlist/api/vote/' . $code)) ?>"
     data-items="<?= e(json_encode($items)) ?>">
    <div class="vote-head">
        <div class="vote-head-text">
            <h1 class="vote-title"><?= e($room['list_name']) ?></h1>
            <p class="muted">Voting as <?= e($voter['voter_name']) ?></p>
        </div>
        <?php if ($hostUrl !== null): ?>
            <a class="btn btn-secondary btn-sm" href="<?= e($hostUrl) ?>">Host page</a>
        <?php endif; ?>
    </div>

    <div class="vote-progress">
        <progress id="voteProgress" max="<?= count($items) ?>" value="0" aria-label="Items you have answered"></progress>
        <span id="voteCount"></span>
    </div>

    <p class="alert alert-error" id="voteError" role="alert" hidden></p>

    <section class="vote-stage" id="voteStage" aria-label="Item to vote on">
        <div class="vote-media" id="voteMedia" data-lightbox-group></div>
        <p class="vote-question" id="voteQuestion" aria-live="polite"></p>
        <div class="vote-tiers" role="group" aria-label="Tiers">
            <?php foreach (\Modules\Tierlist\Store::TIERS as $tier): ?>
                <button type="button" class="tier-btn tier-<?= strtolower($tier) ?>" data-tier="<?= $tier ?>" aria-pressed="false"><?= $tier ?></button>
            <?php endforeach; ?>
        </div>
        <div class="vote-nav">
            <button type="button" class="btn btn-secondary btn-sm" id="backBtn">Back</button>
            <button type="button" class="btn btn-secondary btn-sm" id="skipBtn">Skip</button>
        </div>
    </section>

    <section class="card vote-done" id="voteDone" hidden>
        <h2 class="showdown-heading" id="voteDoneTitle" tabindex="-1">All done</h2>
        <p>Your votes are in. The results appear here when the host finishes the vote. Until then, tap any item below to change your vote.</p>
    </section>

    <section class="card" id="voteGone" hidden>
        <h2 class="showdown-heading">You're no longer in this room</h2>
        <p>The host cancelled the vote, or this browser was away too long. If the vote is still open, you can <a href="<?= e(url('/tierlist/join?code=' . $code)) ?>">join again</a>.</p>
    </section>

    <section class="vote-strip-section" id="voteStripSection" aria-labelledby="voteStripTitle">
        <h2 class="vote-strip-title" id="voteStripTitle">Your votes</h2>
        <div class="vote-strip" id="voteStrip"></div>
    </section>
</div>
