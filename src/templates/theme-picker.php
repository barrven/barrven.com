<?php
declare(strict_types=1);

/**
 * The header's theme picker, required from layout.php. A <details> disclosure
 * holding a form, so it works without JavaScript (the form posts to /theme and
 * comes back); core/theme.js applies the choice at once and posts it with
 * fetch instead. One button per file in public/assets/core/themes/.
 *
 * @var array  $themes       Core\Theme::all()
 * @var string $themeChoice  a theme id or 'system'
 * @var array  $systemDark
 * @var array  $systemLight
 * @var string $currentPath
 */
$swatch = static fn (array $t): string => '--sw-bg: ' . $t['bg'] . '; --sw-a: ' . $t['accent'] . '; --sw-b: ' . $t['accent2'];
?>
            <details class="theme-picker" data-theme-picker>
                <summary class="theme-toggle" aria-label="Colour theme" title="Colour theme">
                    <svg class="theme-icon theme-icon--light" viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><circle cx="12" cy="12" r="4.2" fill="none" stroke="currentColor" stroke-width="1.8"/><path d="M12 2.5v2.2M12 19.3v2.2M2.5 12h2.2M19.3 12h2.2M5.3 5.3l1.55 1.55M17.15 17.15l1.55 1.55M5.3 18.7l1.55-1.55M17.15 6.85l1.55-1.55" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
                    <svg class="theme-icon theme-icon--dark" viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><path d="M20 14.6A8.2 8.2 0 0 1 9.4 4a8.2 8.2 0 1 0 10.6 10.6Z" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/></svg>
                </summary>
                <form class="theme-menu" method="post" action="<?= e(url('/theme')) ?>" data-theme-form>
                    <?= csrf_field() ?>
                    <input type="hidden" name="return" value="<?= e($currentPath) ?>">
                    <p class="theme-menu-title">Theme</p>
                    <button type="submit" class="theme-option" name="theme" value="system" aria-pressed="<?= $themeChoice === Core\Theme::SYSTEM ? 'true' : 'false' ?>">
                        <span class="theme-swatch theme-swatch--system" style="--sw-light: <?= e($systemLight['bg']) ?>; --sw-dark: <?= e($systemDark['bg']) ?>"></span>
                        <span class="theme-option-label">System<small>Matches your device</small></span>
                    </button>
<?php foreach ($themes as $t): ?>
                    <button type="submit" class="theme-option" name="theme" value="<?= e($t['id']) ?>" aria-pressed="<?= $themeChoice === $t['id'] ? 'true' : 'false' ?>"
                        data-href="<?= e(asset('core/themes/' . $t['id'] . '.css')) ?>" data-scheme="<?= e($t['scheme']) ?>" data-bg="<?= e($t['bg']) ?>">
                        <span class="theme-swatch" style="<?= e($swatch($t)) ?>"></span>
                        <span class="theme-option-label"><?= e($t['label']) ?></span>
                    </button>
<?php endforeach; ?>
                </form>
            </details>
