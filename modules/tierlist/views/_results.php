<?php
declare(strict_types=1);

/**
 * Final Showdown results: the top 3 as a podium, then the other S-tier items.
 *
 * @var array{top: list<array{file_name: string, points: int, rank: int}>, others: list<array{file_name: string, points: int, rank: int}>} $results
 * @var string $fileBase  URL prefix the item files are served from
 */
$medal = [1 => 'gold', 2 => 'silver', 3 => 'bronze'];
$media = static function (string $name) use ($fileBase): string {
    $src = e($fileBase . '/' . $name);
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));

    return in_array($ext, ['mp4', 'webm', 'ogv', 'ogg', 'mov'], true)
        ? '<video src="' . $src . '" muted loop playsinline preload="metadata" class="showdown-media" tabindex="0" title="Click to expand"></video>'
        : '<img src="' . $src . '" alt="" loading="lazy" class="showdown-media" tabindex="0" title="Click to expand">';
};
?>
<section class="showdown-results" aria-labelledby="showdownResultsTitle" data-lightbox-group>
    <h2 id="showdownResultsTitle" class="showdown-heading">Final Showdown results</h2>

    <div class="showdown-podium">
        <?php foreach ($results['top'] as $item): ?>
            <figure class="showdown-place showdown-place-<?= $medal[$item['rank']] ?? 'bronze' ?>">
                <span class="showdown-rank">#<?= (int) $item['rank'] ?></span>
                <?= $media($item['file_name']) ?>
                <figcaption><?= (int) $item['points'] ?> pts</figcaption>
            </figure>
        <?php endforeach; ?>
    </div>

    <?php if ($results['others'] !== []): ?>
        <h3 class="showdown-subheading">Also in S tier</h3>
        <div class="showdown-others">
            <?php foreach ($results['others'] as $item): ?>
                <figure class="showdown-other">
                    <span class="showdown-rank">#<?= (int) $item['rank'] ?></span>
                    <?= $media($item['file_name']) ?>
                    <figcaption><?= (int) $item['points'] ?> pts</figcaption>
                </figure>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>
