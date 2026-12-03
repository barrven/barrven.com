<?php
declare(strict_types=1);

/**
 * @var array{list_id: int, list_name: string} $list
 * @var string $code
 * @var list<string> $items  S-tier file names
 */
$listId = (int) $list['list_id'];
?>
<div class="showdown" id="showdown" data-mode="host"
     data-code="<?= e($code) ?>"
     data-api-base="<?= e(url('/tierlist/api/lists/' . $listId)) ?>"
     data-status-url="<?= e(url('/tierlist/api/showdown/' . $code . '/status')) ?>"
     data-join-path="<?= e(url('/tierlist/join')) ?>">
    <p class="eyebrow">Tier List Maker</p>
    <div class="tierlist-toolbar">
        <div>
            <h1 class="page-title">Final Showdown</h1>
            <p class="muted"><?= e($list['list_name']) ?>: editing is locked until this ends.</p>
        </div>
        <div class="btn-row">
            <a class="btn btn-secondary btn-sm" href="<?= e(url('/tierlist/join?code=' . $code)) ?>">Vote too</a>
            <button type="button" class="btn btn-secondary btn-sm" id="endNowBtn">End now</button>
            <button type="button" class="btn btn-danger btn-sm" id="cancelBtn">Cancel showdown</button>
        </div>
    </div>

    <div class="showdown-code card">
        <p class="eyebrow">Room code</p>
        <p class="showdown-code-value" id="roomCode"><?= e($code) ?></p>
        <div class="showdown-qr" id="joinQr" role="img" aria-label="QR code for the join link"></div>
        <p class="muted">Scan the QR code, share this link, or send people to the join page to enter the code:</p>
        <p><a id="joinLink" href="<?= e(url('/tierlist/join?code=' . $code)) ?>"><?= e(url('/tierlist/join?code=' . $code)) ?></a></p>
        <p class="muted">The showdown ends on its own once everyone who has joined has submitted a ranking.</p>
    </div>

    <p class="alert alert-error" id="hostError" hidden></p>

    <div class="showdown-columns">
        <section class="card">
            <h2 class="showdown-heading">Voters</h2>
            <ul class="showdown-voters" id="voterList"><li class="muted">Nobody has joined yet.</li></ul>
        </section>
        <section class="card">
            <h2 class="showdown-heading">S tier (<?= count($items) ?>)</h2>
            <div class="showdown-items">
                <?php foreach ($items as $name): ?>
                    <?php $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION)); ?>
                    <?php if (in_array($ext, ['mp4', 'webm', 'ogv', 'ogg', 'mov'], true)): ?>
                        <video class="showdown-media" src="<?= e(url('/tierlist/showdown/' . $code . '/files/' . $name)) ?>" muted loop playsinline preload="metadata"></video>
                    <?php else: ?>
                        <img class="showdown-media" src="<?= e(url('/tierlist/showdown/' . $code . '/files/' . $name)) ?>" alt="" loading="lazy">
                    <?php endif; ?>
                <?php endforeach; ?>
            </div>
        </section>
    </div>
</div>
