<?php
declare(strict_types=1);

/** @var string $active dashboard|feedback|donations|users|devices */
$links = ['dashboard' => ['/admin', 'Dashboard'], 'feedback' => ['/admin/feedback', 'Feedback'], 'donations' => ['/admin/donations', 'Donations'], 'users' => ['/admin/users', 'Site accounts'], 'devices' => ['/admin/devices', 'Devices']];
?>
<nav class="admin-nav" aria-label="Admin sections">
    <?php foreach ($links as $key => [$href, $label]): ?>
        <a href="<?= e(url($href)) ?>"<?= $key === $active ? ' aria-current="page"' : '' ?>><?= e($label) ?></a>
    <?php endforeach; ?>
</nav>
