<?php
declare(strict_types=1);

/**
 * @var list<array<string, mixed>> $items
 * @var int                        $matches
 * @var int                        $total
 * @var int                        $unread
 * @var list<string>               $products
 * @var array<string, mixed>       $filter
 * @var string                     $done
 */
$messages = ['deleted' => 'Feedback deleted.', 'allread' => 'Everything marked as read.', 'unread' => 'Marked as unread.'];
?>
<section class="admin-dashboard">
    <div class="admin-toolbar">
        <div>
            <p class="eyebrow">Admin</p>
            <h1 class="page-title">Feedback</h1>
        </div>
        <?= Core\View::render('admin', '_nav', ['active' => 'feedback']) ?>
    </div>

    <?php if (isset($messages[$done])): ?>
        <div class="alert alert-success" role="status"><?= e($messages[$done]) ?></div>
    <?php endif; ?>

    <div class="card">
        <form method="get" action="<?= e(url('/admin/feedback')) ?>" class="admin-search">
            <label for="q" class="muted"><?= (int) $total ?> total, <?= (int) $unread ?> unread. <a href="<?= e(url('/admin/feedback/keys')) ?>">App keys</a></label>
            <input class="input" type="search" id="q" name="q" value="<?= e($filter['q']) ?>" maxlength="100" placeholder="Search message or product">
            <select class="input" name="product" aria-label="Product">
                <option value="">All products</option>
                <?php foreach ($products as $p): ?>
                    <option value="<?= e($p) ?>"<?= $p === $filter['product'] ? ' selected' : '' ?>><?= e($p) ?></option>
                <?php endforeach; ?>
            </select>
            <select class="input" name="status" aria-label="Status">
                <option value="">Any status</option>
                <?php foreach (Modules\Feedback\Store::STATUSES as $s): ?>
                    <option value="<?= e($s) ?>"<?= $s === $filter['status'] ? ' selected' : '' ?>><?= e(ucfirst($s)) ?></option>
                <?php endforeach; ?>
            </select>
            <label><input type="checkbox" name="unread" value="1"<?= $filter['unread'] ? ' checked' : '' ?>> Unread only</label>
            <button type="submit" class="btn btn-secondary">Filter</button>
        </form>

        <?php if ($unread > 0): ?>
            <form method="post" action="<?= e(url('/admin/feedback/mark-all-read')) ?>">
                <?= csrf_field() ?>
                <button type="submit" class="btn btn-secondary">Mark all <?= (int) $unread ?> as read</button>
            </form>
        <?php endif; ?>

        <?php if ($items === []): ?>
            <p class="muted">No feedback matches.</p>
        <?php else: ?>
            <div class="admin-table-wrap">
                <table class="admin-table">
                    <thead>
                        <tr><th>Received</th><th>Product</th><th>Type</th><th>Message</th><th>Status</th><th></th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($items as $f): ?>
                            <?php $isUnread = $f['read_at'] === null; ?>
                            <tr>
                                <td><?= e(date('Y-m-d H:i', (int) $f['created_at'])) ?></td>
                                <td><?= e($f['product']) ?> <span class="muted"><?= e($f['version']) ?></span></td>
                                <td><?= e($f['type']) ?></td>
                                <td><?= $isUnread ? '<strong>' : '' ?><?= e(mb_strimwidth($f['summary'] !== '' ? $f['summary'] : $f['message'], 0, 90, '…')) ?><?= $isUnread ? '</strong>' : '' ?>
                                    <?php if ((int) $f['attachments'] > 0): ?><span class="muted"> · <?= (int) $f['attachments'] ?> file(s)</span><?php endif; ?></td>
                                <td><?= e($isUnread ? 'Unread' : ucfirst((string) $f['status'])) ?></td>
                                <td><a href="<?= e(url('/admin/feedback/' . (int) $f['id'])) ?>">Open</a></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php if ($matches > count($items)): ?>
                <p class="muted">Showing the newest <?= count($items) ?> of <?= (int) $matches ?>. Filter to narrow.</p>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</section>
