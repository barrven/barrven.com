<?php

declare(strict_types=1);

use Core\Seo;
use Core\View;

// One page per tab. Every tab's HTML holds all three panels, so each URL needs
// its own title and description, and /resume/it-support (the same as /resume)
// names /resume as canonical.
$tabs = [
    'it' => [
        'title' => 'Resume: IT support and systems administration',
        'description' => 'IT generalist resume: five years supporting Windows, macOS, Linux and cloud environments, Microsoft 365, Azure AD, VPN, VMware, and PowerShell, VBA and Python automation.',
    ],
    'dev' => [
        'title' => 'Resume: developer and automations',
        'description' => 'Developer resume: automations developer who wrote and documented 150+ PowerShell, VBA and Python scripts, with SQL reporting and QA testing. Computer Programmer Analyst graduate.',
    ],
    'music' => [
        'title' => 'Resume: professional trombonist',
        'description' => 'Music resume: professional trombonist, principal baritone of Hannaford Street Silver Band and member of iTromboni, performing in orchestral, brass band and Latin settings.',
    ],
];

$page = static fn (string $tab, ?string $canonical = null): Closure => static fn (): Core\Response => View::page('resume', 'index', ['tab' => $tab], [
    'title' => $tabs[$tab]['title'],
    'description' => $tabs[$tab]['description'],
    'canonical' => $canonical,
    'jsonld' => [[
        '@type' => 'ProfilePage',
        'name' => $tabs[$tab]['title'],
        'mainEntity' => Seo::person(),
    ]],
    'styles' => ['resume/resume.css'],
    'scripts' => ['resume/resume.js'],
]);

return [
    'title' => 'Resume',
    'nav' => 'Resume',
    'url' => '/resume',
    'order' => 40,
    'sitemap' => static fn (): array => [['loc' => '/resume'], ['loc' => '/resume/developer'], ['loc' => '/resume/music']],
    'routes' => [
        ['GET', '/resume', $page('it')],
        ['GET', '/resume/it-support', $page('it', '/resume')],
        ['GET', '/resume/developer', $page('dev')],
        ['GET', '/resume/music', $page('music')],
    ],
];
