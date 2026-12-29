<?php
declare(strict_types=1);

/**
 * A finished group vote: the tiers the group chose, with the votes on each item.
 *
 * @var array{room_code: string, list_name: string} $room
 * @var array<string, list<array{file_name: string, votes: array<string, int>}>> $tiers  '' = nobody voted
 * @var int $voterCount
 * @var string|null $listUrl  the list, for its owner
 */
$item = static function (array $row) use ($room): void { ?>
    <figure class="vote-result">
        <?= \Core\View::render('tierlist', '_media_preview', ['base' => url('/tierlist/vote/' . $room['room_code']), 'name' => $row['file_name']]) ?>
        <figcaption>
            <?php foreach ($row['votes'] as $tier => $count): ?>
                <span class="vote-chip tier-<?= strtolower($tier) ?>"><?= e($tier) ?>&nbsp;<?= (int) $count ?></span>
            <?php endforeach; ?>
        </figcaption>
    </figure>
<?php };
?>
<div class="showdown">
    <p class="eyebrow">Tier List Maker</p>
    <div class="tierlist-toolbar">
        <div>
            <h1 class="page-title">Group vote results</h1>
            <p class="muted"><?= e($room['list_name']) ?> &middot; <?= $voterCount ?> <?= $voterCount === 1 ? 'person' : 'people' ?> voted</p>
        </div>
        <?php if ($listUrl !== null): ?>
            <a class="btn btn-sm" href="<?= e($listUrl) ?>">Go to the list</a>
        <?php endif; ?>
    </div>

    <div class="tier-list" data-lightbox-group>
        <?php foreach (\Modules\Tierlist\Store::TIERS as $tier): ?>
            <div class="tier-row tier-<?= strtolower($tier) ?>">
                <div class="tier-label"><?= $tier ?></div>
                <div class="tier-content"><?php array_map($item, $tiers[$tier]); ?></div>
            </div>
        <?php endforeach; ?>
    </div>

    <?php if ($tiers[''] !== []): ?>
        <section class="card">
            <h2 class="showdown-heading">Nobody voted on these</h2>
            <p>They stayed where they were in the list.</p>
            <div class="tier-content" data-lightbox-group><?php array_map($item, $tiers['']); ?></div>
        </section>
    <?php endif; ?>
</div>
