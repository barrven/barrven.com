<?php
declare(strict_types=1);

/**
 * A list opened from its share link: view only, no sign-in.
 *
 * @var array{list_id: int, list_name: string, share_token: string} $list
 * @var array<string, list<string>> $tiers  file names by tier; 'L' = unranked
 * @var array{top: list<array>, others: list<array>}|null $results  latest Final Showdown results
 * @var string $base  URL prefix the item files are served from
 */
$item = static function (string $name) use ($base): void {
    echo \Core\View::render('tierlist', '_media_preview', ['base' => $base, 'name' => $name]);
};
?>
<div class="shared-list">
    <p class="eyebrow">Tier List Maker</p>
    <div class="tierlist-toolbar">
        <div>
            <h1 class="page-title"><?= e($list['list_name']) ?></h1>
            <p class="muted">Shared tier list, view only</p>
        </div>
        <a class="btn btn-secondary btn-sm" href="<?= e(url('/tierlist')) ?>">Make your own</a>
    </div>

    <?php if ($results !== null): ?>
        <?= \Core\View::render('tierlist', '_results', ['results' => $results, 'fileBase' => $base . '/files']) ?>
    <?php endif; ?>

    <div class="tier-list" data-lightbox-group>
        <?php foreach (\Modules\Tierlist\Store::TIERS as $tier): ?>
            <div class="tier-row tier-<?= strtolower($tier) ?>">
                <div class="tier-label"><?= $tier ?></div>
                <div class="tier-content"><?php array_map($item, $tiers[$tier]); ?></div>
            </div>
        <?php endforeach; ?>
    </div>

    <?php if ($tiers['L'] !== []): ?>
        <section class="card">
            <h2 class="showdown-heading">Not ranked yet</h2>
            <div class="tier-content" data-lightbox-group><?php array_map($item, $tiers['L']); ?></div>
        </section>
    <?php endif; ?>
</div>
