<?php
declare(strict_types=1);

/**
 * The one page shell every module renders inside.
 *
 * @var string      $content       the module view's HTML
 * @var string|null $title
 * @var string[]    $styles        extra stylesheets under public/assets
 * @var string[]    $scripts       extra scripts under public/assets
 * @var string      $layout        'default' | 'wide'
 * @var string      $activeModule
 * @var array       $navItems
 * @var array       $seo           search/sharing options, see Core\Seo
 */
$currentPath = Core\Request::path();
$themes = Core\Theme::all();
$themeChoice = Core\Theme::choice();
$theme = Core\Theme::initial();
$systemDark = $themes[Core\Theme::SYSTEM_DARK];
$systemLight = $themes[Core\Theme::SYSTEM_LIGHT];
?>
<!DOCTYPE html>
<html lang="en" data-theme="<?= e($theme) ?>" data-scheme="<?= e($themes[$theme]['scheme']) ?>" data-theme-choice="<?= e($themeChoice) ?>" data-theme-dark="<?= e($systemDark['id']) ?>" data-theme-light="<?= e($systemLight['id']) ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <!-- Not deferred: picks the light or dark system theme before first paint. -->
    <script src="<?= e(asset('core/theme.js')) ?>"></script>
<?php if ($themeChoice === Core\Theme::SYSTEM): ?>
    <meta name="theme-color" content="<?= e($systemDark['bg']) ?>" media="(prefers-color-scheme: dark)">
    <meta name="theme-color" content="<?= e($systemLight['bg']) ?>" media="(prefers-color-scheme: light)">
<?php else: ?>
    <meta name="theme-color" content="<?= e($themes[$theme]['bg']) ?>">
<?php endif; ?>
    <meta name="csrf-token" content="<?= e(csrf_token()) ?>">
<?php
$pageTitle = !empty($seo['titleFull'])
    ? (string) $seo['titleFull']
    : ($title ? $title . ' · ' : '') . APP_NAME;
?>
    <title><?= e($pageTitle) ?></title>
<?= Core\Seo::tags($seo, $pageTitle, $currentPath) ?>
    <link rel="icon" href="/favicon.ico" sizes="any">
    <link rel="icon" type="image/png" sizes="32x32" href="<?= e(asset('core/favicon/favicon-32x32.png')) ?>">
    <link rel="icon" type="image/png" sizes="16x16" href="<?= e(asset('core/favicon/favicon-16x16.png')) ?>">
    <link rel="apple-touch-icon" href="<?= e(asset('core/favicon/apple-touch-icon.png')) ?>">
    <link rel="manifest" href="<?= e(asset('core/favicon/site.webmanifest')) ?>">
<?php foreach (Core\Theme::stylesheets() as $sheet): ?>
    <link rel="stylesheet" href="<?= e(asset($sheet)) ?>" data-theme-css="<?= e(basename($sheet, '.css')) ?>">
<?php endforeach; ?>
    <link rel="stylesheet" href="<?= e(asset('core/site.css')) ?>">
<?php foreach ($styles as $style): ?>
    <link rel="stylesheet" href="<?= e(asset($style)) ?>">
<?php endforeach; ?>
    <script src="<?= e(asset('core/site.js')) ?>" defer></script>
    <script src="<?= e(asset('core/contact.js')) ?>" defer></script>
    <script src="<?= e(asset('core/consent.js')) ?>" defer></script>
    <script src="<?= e(asset('core/visit.js')) ?>" defer></script>
<?php foreach ($scripts as $script): ?>
    <script src="<?= e(asset($script)) ?>" defer></script>
<?php endforeach; ?>
</head>
<body class="module-<?= e($activeModule) ?>">
    <header class="site-header">
        <nav class="navbar">
            <a href="<?= e(url('/')) ?>" class="brand"><?= e(APP_NAME) ?></a>
            <button class="nav-toggle" id="navToggle" type="button" aria-label="Toggle menu" aria-expanded="false" aria-controls="navLinks">
                <span></span><span></span><span></span>
            </button>
            <ul class="nav-links" id="navLinks">
<?php foreach ($navItems as $item):
    $isActive = $item['url'] === '/'
        ? $currentPath === '/'
        : ($currentPath === $item['url'] || str_starts_with($currentPath, $item['url'] . '/'));
    if ($item['url'] === '/projects'):
        $projects = Core\Modules::projects();
        $inProject = false;
        foreach ($projects as $project) {
            if ($project['name'] === $activeModule) {
                $inProject = true;
            }
        }
        $isActive = $isActive || $inProject;
?>
                <li class="nav-dropdown">
                    <div class="nav-dropdown-group<?= $isActive ? ' active' : '' ?>">
                        <a href="<?= e($item['url']) ?>"<?= $isActive ? ' class="active"' : '' ?><?= $currentPath === $item['url'] ? ' aria-current="page"' : '' ?>><?= e($item['label']) ?></a>
                        <button class="nav-dropdown-toggle silver-shimmer<?= $isActive ? ' active' : '' ?>" type="button" aria-label="Show projects" aria-expanded="false" aria-haspopup="true" aria-controls="projectsMenu">
                            <svg viewBox="0 0 16 16" width="16" height="16" aria-hidden="true"><path d="M3 5.5 8 11.5l5-6" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round"/></svg>
                        </button>
                    </div>
                    <ul class="nav-dropdown-menu" id="projectsMenu" hidden>
<?php foreach ($projects as $project):
    $projectActive = $project['name'] === $activeModule;
?>
                        <li><a href="<?= e($project['url']) ?>"<?= $projectActive ? ' class="active" aria-current="page"' : '' ?>><?= e($project['title']) ?></a></li>
<?php endforeach; ?>
                    </ul>
                </li>
<?php continue; endif; ?>
                <li><a href="<?= e($item['url']) ?>"<?= $isActive ? ' class="active" aria-current="page"' : '' ?>><?= e($item['label']) ?></a></li>
<?php endforeach; ?>
                <li><button type="button" class="nav-contact" data-contact-open>Contact me</button></li>
            </ul>
<?php require __DIR__ . '/account-badge.php'; ?>
<?php require __DIR__ . '/theme-picker.php'; ?>
        </nav>
    </header>

    <main class="site-main site-main--<?= e($layout) ?>">
<?= $content ?>
    </main>

<?php $showConsent = !str_starts_with($currentPath, '/admin'); // the owner never needs the banner ?>
<?php if ($layout !== 'app'): ?>
    <footer class="site-footer">
        <a href="<?= e(url('/privacy')) ?>">Privacy</a>
        <span aria-hidden="true">·</span>
        <a href="<?= e(url('/donate')) ?>">Support this site</a>
<?php if ($showConsent): ?>
        <span aria-hidden="true">·</span>
        <button type="button" data-consent-open>Cookie settings</button>
<?php endif; ?>
    </footer>
<?php endif; ?>

<?php require __DIR__ . '/contact-dialog.php'; ?>
<?php if ($showConsent) { require __DIR__ . '/consent-banner.php'; } ?>

</body>
</html>
