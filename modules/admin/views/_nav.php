<?php
declare(strict_types=1);

/** @var string $active dashboard|feedback|questions|donations|users|ips|devices */
$links = ['dashboard' => ['/admin', 'Dashboard'], 'feedback' => ['/admin/feedback', 'Feedback'], 'questions' => ['/admin/questions', 'Quiz questions'], 'donations' => ['/admin/donations', 'Donations'], 'users' => ['/admin/users', 'Site accounts'], 'ips' => ['/admin/ips', 'Visitor IPs'], 'devices' => ['/admin/devices', 'Devices']];
?>
<nav class="admin-nav" aria-label="Admin sections">
    <?php foreach ($links as $key => [$href, $label]): ?>
        <a href="<?= e(url($href)) ?>"<?= $key === $active ? ' aria-current="page"' : '' ?>><?= e($label) ?></a>
    <?php endforeach; ?>
</nav>
