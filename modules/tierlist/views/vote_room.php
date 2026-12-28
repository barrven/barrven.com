<?php
declare(strict_types=1);

/**
 * A voter's page. vote.js follows the room: the lobby, then whichever item the room is on.
 *
 * @var array{room_code: string, list_name: string} $room
 * @var array{voter_id: int, voter_name: string} $voter
 * @var list<string> $items  file names being voted on
 */
$code = $room['room_code'];
?>
<div class="vote-room" id="tierVote" data-mode="room"
     data-room-base="<?= e(url('/tierlist/vote/' . $code)) ?>"
     data-status-url="<?= e(url('/tierlist/api/vote/' . $code . '/status')) ?>"
     data-vote-url="<?= e(url('/tierlist/api/vote/' . $code)) ?>"
     data-items="<?= e(json_encode($items)) ?>">
    <div class="vote-head">
        <h1 class="vote-title"><?= e($room['list_name']) ?></h1>
        <p class="muted">Voting as <?= e($voter['voter_name']) ?></p>
    </div>

    <p class="alert alert-error" id="voteError" role="alert" hidden></p>

    <section class="card" id="voteLobby" hidden>
        <h2 class="showdown-heading">You're in</h2>
        <p>The first item appears here when the host starts the vote.</p>
        <p class="vote-waiting" id="voteLobbyCount"></p>
    </section>

    <section class="vote-stage" id="voteStage" aria-label="Item to vote on" hidden>
        <?= \Core\View::render('tierlist', '_vote_stage', ['canVote' => true]) ?>
    </section>

    <section class="card" id="voteGone" hidden>
        <h2 class="showdown-heading">You're no longer in this room</h2>
        <p>The host cancelled the vote, or this browser was away too long. If the vote is still open, you can <a href="<?= e(url('/tierlist/join?code=' . $code)) ?>">join again</a>.</p>
    </section>
</div>
