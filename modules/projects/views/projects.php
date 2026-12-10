<?php
declare(strict_types=1);

/** @var array $projects modules with 'project' => true */

// Projects that live on their own site rather than as a module here.
$external = [
    [
        'title' => 'Cat-GPT',
        'description' => 'A chatbot where you talk to characters: a cat that only meows and purrs, a dog, a pirate, a tech bro, and any you create yourself. Adds voices, character duets and optional accounts.',
        'url' => 'https://mycatgpt.com',
        'label' => 'Visit mycatgpt.com',
    ],
];
?>
<section>
    <p class="eyebrow">Code</p>
    <h1>Projects</h1>
    <p class="lede">Here are some fun things I made.</p>

    <?php if ($projects === [] && $external === []): ?>
        <p class="lede">No projects listed yet.</p>
    <?php else: ?>
        <div class="card-grid">
            <?php foreach ($projects as $project): ?>
                <div class="card">
                    <h3><?= e($project['title']) ?></h3>
                    <p><?= e($project['description']) ?></p>
                    <a href="<?= e($project['url']) ?>" class="card-link">Open project &rarr;</a>
                </div>
            <?php endforeach; ?>
            <?php foreach ($external as $project): ?>
                <div class="card">
                    <h3><?= e($project['title']) ?></h3>
                    <p><?= e($project['description']) ?></p>
                    <a href="<?= e($project['url']) ?>" class="card-link" target="_blank" rel="noopener"><?= e($project['label']) ?> &rarr;</a>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>

<?php
$olderRepo = 'https://github.com/barrven/javascript-html-css-practice';
$olderProjects = [
    ['Amortization Schedule', 'A loan calculator that builds a payment-by-payment amortization table.', 'ammortization-schedule/index.html'],
    ['Blocks Game', 'A 2D building-blocks sandbox: drag blocks around a container, add more, and change their colour and size.', 'blocks-game/draggable-div-with-container.html'],
    ['Canvas Square Spiral', 'Canvas drawing experiments that render a square spiral, with and without user input.', 'canvas_draw_squareSpiral/user-input.html'],
    ['Text Analyzer', 'Paste in some text and get statistics about it.', 'text-analyzer/index.html'],
];
?>
<section class="older-projects">
    <h2>Older projects (2020 - 2022)</h2>
    <p class="lede">Early front-end practice projects, built with plain HTML, CSS and JavaScript.</p>

    <div class="card-grid">
        <?php foreach ($olderProjects as [$title, $description, $page]): ?>
            <div class="card">
                <h3><?= e($title) ?></h3>
                <p><?= e($description) ?></p>
                <a href="<?= e(asset('older/' . $page)) ?>" class="card-link" target="_blank" rel="noopener">Open project &rarr;</a>
            </div>
        <?php endforeach; ?>
    </div>

    <p class="btn-row older-projects-repo">
        <a href="<?= e($olderRepo) ?>" class="btn btn-secondary" target="_blank" rel="noopener">
            <svg width="20" height="20" viewBox="0 0 16 16" fill="currentColor" aria-hidden="true"><path d="M8 0C3.58 0 0 3.58 0 8c0 3.54 2.29 6.53 5.47 7.59.4.07.55-.17.55-.38 0-.19-.01-.82-.01-1.49-2.01.37-2.53-.49-2.69-.94-.09-.23-.48-.94-.82-1.13-.28-.15-.68-.52-.01-.53.63-.01 1.08.58 1.23.82.72 1.21 1.87.87 2.33.66.07-.52.28-.87.51-1.07-1.78-.2-3.64-.89-3.64-3.95 0-.87.31-1.59.82-2.15-.08-.2-.36-1.02.08-2.12 0 0 .67-.21 2.2.82.64-.18 1.32-.27 2-.27s1.36.09 2 .27c1.53-1.04 2.2-.82 2.2-.82.44 1.1.16 1.92.08 2.12.51.56.82 1.27.82 2.15 0 3.07-1.87 3.75-3.65 3.95.29.25.54.73.54 1.48 0 1.07-.01 1.93-.01 2.2 0 .21.15.46.55.38A8.01 8.01 0 0 0 16 8c0-4.42-3.58-8-8-8z"/></svg>
            View on GitHub
        </a>
    </p>
</section>

<?php
$demos = [
    [
        'title' => 'RSVP Form (2023)',
        'intro' => null,
        'items' => [
            'Access invitation with a four-digit code',
            'Add or remove guest from invitation',
            'Add RSVP message and status',
            'Edit responses later',
            'Uses MySQL database and NextJS',
        ],
        'repo' => null,
        'video' => 'iV9a8iK1_fg',
    ],
    [
        'title' => 'Expense Tracker Using Python and Tkinter GUI (2020)',
        'intro' => null,
        'items' => [
            'Enter and store expenses per category per month',
            'View expenses per category for a given month, as well as average expenses per category for the year',
            'Above or below everage indicator',
            'Display percentage of expenses from each category out of the total monthly expenses',
            'Uses SQLite database',
            'Uses Tkinter Python OOP approach',
            'Uses Tkinter GUI',
        ],
        'repo' => 'https://github.com/barrven/python-expenseTracker',
        'video' => 'oZlvMcfwYgU',
    ],
    [
        'title' => 'Client Notification Manager (2019)',
        'intro' => [
            'This app could be used to notify clients about due dates that could be monthly, quarterly or annually. This application keeps track of clients and notifications that are assigned to them. It sets a schedule for each client and can send an automatic notification, either email or SMS on the appropriate date',
            'This application has the following modules:',
        ],
        'items' => [
            'Clients manager – this module will be used to manage client’s information and facilities' => [
                'Adding a new client',
                'Modifying the client’s information',
                'Archiving a client',
            ],
            'Notification manager – this module provides functionalities' => [
                'Add new notification (email, SMS, Push Notifications',
                'Modify notification (enable /disable/ change name)',
            ],
            'Client’s Notification Manager - managing the type and frequency of sending client’s notifications.' => [
                'Create a notification for a client',
                'Manage client’s notifications',
                'Archive the client’s notifications.',
            ],
            'Additional Features' => [
                'The application is password protected and unauthorized access to any page is redirected to the login page showing an error message indicating login is required',
                'User management module that allows management of user accounts for users who will have access to the application',
                'Log all operations on all four modules (User, Client, Notification, ClientEvent) Storing user , module name, action, DateTime, IP',
                'Add database backup feature. When backup (all table/data) is complete authorized users should be able to download the backup file',
                'An authorized user can restore the database from backup file',
            ],
        ],
        'repo' => 'https://github.com/barrven/w2020-php-assignment2',
        'video' => 'gXufhSRqsBc',
    ],
    [
        'title' => 'React CRUD With Springboot API (2021)',
        'intro' => ['Simple CRUD app with Bootstrap styling that uses rest API running with Springboot and SQL.'],
        'items' => [],
        'repo' => 'https://github.com/barrven/101189284_lab_assignment_1',
        'video' => '4s-neuKYrZ4',
    ],
    [
        'title' => 'Points of Interest Android App (2021)',
        'intro' => null,
        'items' => [
            'Create Retrieve, Update and Delete information about points on a map, and people in your team',
            'Uses Location Services and Uses Google Maps API',
            'Launch email, launch twitter intents',
            'Local storage with SQLite',
        ],
        'repo' => 'https://github.com/barrven/ScavengerHunt',
        'video' => 'nSKwLjCCpdk',
    ],
];
// Newest first, by the year in each title. usort is stable, so same-year demos keep their order.
$demoYear = static fn (array $d): int => preg_match('/\((\d{4})\)\s*$/', $d['title'], $m) ? (int) $m[1] : 0;
usort($demos, static fn (array $a, array $b): int => $demoYear($b) <=> $demoYear($a));
$ghIcon ='<svg width="20" height="20" viewBox="0 0 16 16" fill="currentColor" aria-hidden="true"><path d="M8 0C3.58 0 0 3.58 0 8c0 3.54 2.29 6.53 5.47 7.59.4.07.55-.17.55-.38 0-.19-.01-.82-.01-1.49-2.01.37-2.53-.49-2.69-.94-.09-.23-.48-.94-.82-1.13-.28-.15-.68-.52-.01-.53.63-.01 1.08.58 1.23.82.72 1.21 1.87.87 2.33.66.07-.52.28-.87.51-1.07-1.78-.2-3.64-.89-3.64-3.95 0-.87.31-1.59.82-2.15-.08-.2-.36-1.02.08-2.12 0 0 .67-.21 2.2.82.64-.18 1.32-.27 2-.27s1.36.09 2 .27c1.53-1.04 2.2-.82 2.2-.82.44 1.1.16 1.92.08 2.12.51.56.82 1.27.82 2.15 0 3.07-1.87 3.75-3.65 3.95.29.25.54.73.54 1.48 0 1.07-.01 1.93-.01 2.2 0 .21.15.46.55.38A8.01 8.01 0 0 0 16 8c0-4.42-3.58-8-8-8z"/></svg>';
?>
<section class="demo-videos">
    <h2>Demo videos</h2>

    <?php foreach ($demos as $demo): ?>
        <article class="demo">
            <h3><?= e($demo['title']) ?></h3>
            <?php foreach ($demo['intro'] ?? [] as $para): ?>
                <p><?= e($para) ?></p>
            <?php endforeach; ?>
            <?php if ($demo['items'] !== []): ?>
                <ul>
                    <?php foreach ($demo['items'] as $key => $item): ?>
                        <?php if (is_array($item)): ?>
                            <li><?= e((string) $key) ?>
                                <ul>
                                    <?php foreach ($item as $sub): ?>
                                        <li><?= e($sub) ?></li>
                                    <?php endforeach; ?>
                                </ul>
                            </li>
                        <?php else: ?>
                            <li><?= e($item) ?></li>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <div class="video-frame">
                <iframe src="https://www.youtube-nocookie.com/embed/<?= e($demo['video']) ?>" title="<?= e($demo['title']) ?> video demo" loading="lazy" allow="accelerometer; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share" referrerpolicy="strict-origin-when-cross-origin" allowfullscreen></iframe>
            </div>
            <p class="btn-row">
                <a href="https://youtu.be/<?= e($demo['video']) ?>" class="card-link" target="_blank" rel="noopener">Watch on YouTube &rarr;</a>
                <?php if ($demo['repo']): ?>
                    <a href="<?= e($demo['repo']) ?>" class="btn btn-secondary btn-sm" target="_blank" rel="noopener"><?= $ghIcon ?> View on GitHub</a>
                <?php endif; ?>
            </p>
        </article>
    <?php endforeach; ?>
</section>
