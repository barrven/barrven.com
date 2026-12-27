<?php
declare(strict_types=1);

/**
 * The host's card with the room code, QR code and join link. room.js fills in
 * the QR code and the link's full address.
 *
 * @var string $code
 * @var string $state  what the room is doing, in a few words
 * @var string $note   what happens next
 */
$join = url('/tierlist/join?code=' . $code);
?>
<div class="showdown-code card">
    <p class="eyebrow">Room code</p>
    <p class="showdown-code-value" id="roomCode"><?= e($code) ?></p>
    <div class="showdown-qr" id="joinQr" role="img" aria-label="QR code for the join link"></div>
    <p class="muted">Scan the QR code, share this link, or send people to the join page to enter the code:</p>
    <p><a id="joinLink" href="<?= e($join) ?>"><?= e($join) ?></a></p>
    <p class="muted"><strong><?= e($state) ?></strong> <?= e($note) ?></p>
</div>
