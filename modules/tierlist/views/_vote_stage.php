<?php
declare(strict_types=1);

/**
 * The item the room is voting on, with the tier buttons for someone who has joined. vote.js fills it in.
 *
 * @var bool $canVote
 */
?>
<div class="vote-progress">
    <progress id="voteProgress" value="0" aria-label="Items voted on"></progress>
    <span id="voteCount"></span>
</div>
<div class="vote-media" id="voteMedia" data-lightbox-group></div>
<p class="vote-question" id="voteQuestion" aria-live="polite"></p>
<div class="vote-tally" id="voteTally" hidden></div>
<?php if ($canVote): ?>
    <div class="vote-tiers" id="voteTiers" role="group" aria-label="Tiers">
        <?php foreach (\Modules\Tierlist\Store::TIERS as $tier): ?>
            <button type="button" class="tier-btn tier-<?= strtolower($tier) ?>" data-tier="<?= $tier ?>" aria-pressed="false"><?= $tier ?></button>
        <?php endforeach; ?>
        <button type="button" class="btn btn-secondary btn-sm vote-skip" id="skipBtn" aria-pressed="false">Skip this one</button>
    </div>
<?php endif; ?>
