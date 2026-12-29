<?php
declare(strict_types=1);

/**
 * One item as a small preview that opens in full (lightbox.js).
 *
 * @var string $base  URL prefix that serves the item, under /files and /thumbs
 * @var string $name  stored file name
 */
$full = e($base . '/files/' . $name);
$thumb = e($base . '/thumbs/' . $name);
?>
<?php if (\Modules\Tierlist\Store::isVideo($name)): ?>
<video class="showdown-media" src="<?= $full ?>" poster="<?= $thumb ?>" muted loop playsinline preload="metadata" tabindex="0" title="Click to expand"></video>
<?php else: ?>
<img class="showdown-media" src="<?= $thumb ?>" data-full="<?= $full ?>" alt="" loading="lazy" tabindex="0" title="Click to expand">
<?php endif; ?>
