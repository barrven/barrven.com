<?php
declare(strict_types=1);

/**
 * One item of a group vote as a small preview that opens in full (lightbox.js).
 *
 * @var string $code
 * @var string $name  stored file name
 */
$base = url('/tierlist/vote/' . $code);
$full = e($base . '/files/' . $name);
$thumb = e($base . '/thumbs/' . $name);
?>
<?php if (\Modules\Tierlist\Store::isVideo($name)): ?>
<video class="showdown-media" src="<?= $full ?>" poster="<?= $thumb ?>" muted loop playsinline preload="metadata" tabindex="0" title="Click to expand"></video>
<?php else: ?>
<img class="showdown-media" src="<?= $thumb ?>" data-full="<?= $full ?>" alt="" loading="lazy" tabindex="0" title="Click to expand">
<?php endif; ?>
