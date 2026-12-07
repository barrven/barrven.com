<?php
declare(strict_types=1);

/**
 * @var array<string, mixed>       $item
 * @var list<array<string, mixed>> $attachments
 * @var string                     $done
 */
$modules = json_decode((string) $item['open_modules'], true) ?: [];
$custom = json_decode((string) $item['custom'], true) ?: [];
$fields = [
    'Product' => $item['product'] . ' ' . $item['version'] . ($item['app_build'] !== '' ? ' (build ' . $item['app_build'] . ')' : ''),
    'Type' => $item['type'],
    'Client' => $item['client'],
    'Received' => date('Y-m-d H:i', (int) $item['created_at']),
    'Platform' => $item['platform'],
    'OS' => $item['os'],
    'Locale' => $item['locale'],
    'Active screen' => $item['active_screen'],
    'Contact' => (string) ($item['contact_email'] ?? ''),
];
$blocks = ['Message' => $item['message'], 'Steps to reproduce' => $item['steps'], 'Expected' => $item['expected'], 'Actual' => $item['actual']];
?>
<section class="admin-dashboard">
    <div class="admin-toolbar">
        <div>
            <p class="eyebrow"><a href="<?= e(url('/admin/feedback')) ?>">← Feedback</a></p>
            <h1 class="page-title"><?= e($item['summary'] !== '' ? $item['summary'] : 'Feedback #' . $item['id']) ?></h1>
        </div>
        <?= Core\View::render('admin', '_nav', ['active' => 'feedback']) ?>
    </div>

    <?php if ($done === 'saved'): ?>
        <div class="alert alert-success" role="status">Saved.</div>
    <?php endif; ?>

    <div class="card">
        <dl>
            <?php foreach ($fields as $label => $value): ?>
                <?php if ((string) $value !== ''): ?>
                    <dt class="muted"><?= e($label) ?></dt>
                    <dd><?= e($value) ?></dd>
                <?php endif; ?>
            <?php endforeach; ?>
            <?php if ($modules !== []): ?>
                <dt class="muted">Open modules</dt>
                <dd><?= e(implode(', ', $modules)) ?></dd>
            <?php endif; ?>
            <?php foreach ($custom as $k => $v): ?>
                <dt class="muted"><?= e($k) ?></dt>
                <dd><?= e($v) ?></dd>
            <?php endforeach; ?>
        </dl>
    </div>

    <?php foreach ($blocks as $label => $text): ?>
        <?php if ((string) $text !== ''): ?>
            <div class="card">
                <h2><?= e($label) ?></h2>
                <p style="white-space: pre-wrap"><?= e($text) ?></p>
            </div>
        <?php endif; ?>
    <?php endforeach; ?>

    <?php if ($attachments !== []): ?>
        <div class="card">
            <h2>Attachments</h2>
            <?php foreach ($attachments as $a): ?>
                <?php $href = url('/admin/feedback/attachment/' . (int) $a['id']); ?>
                <?php if ($a['kind'] === 'screenshot'): ?>
                    <p><a href="<?= e($href) ?>"><img src="<?= e($href) ?>" alt="Screenshot: <?= e($a['original_name']) ?>" style="max-width: 100%; height: auto"></a></p>
                <?php else: ?>
                    <p><a href="<?= e($href) ?>"><?= e($a['original_name']) ?></a> <span class="muted">(<?= (int) round((int) $a['size'] / 1000) ?> KB)</span></p>
                <?php endif; ?>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <div class="card">
        <form method="post" action="<?= e(url('/admin/feedback/' . (int) $item['id'])) ?>">
            <?= csrf_field() ?>
            <div class="field">
                <label for="status">Status</label>
                <select class="input" id="status" name="status">
                    <?php foreach (Modules\Feedback\Store::STATUSES as $s): ?>
                        <option value="<?= e($s) ?>"<?= $s === $item['status'] ? ' selected' : '' ?>><?= e(ucfirst($s)) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label for="notes">Notes (only you see these)</label>
                <textarea class="input" id="notes" name="notes" rows="4" maxlength="5000"><?= e($item['notes']) ?></textarea>
            </div>
            <button type="submit" class="btn">Save</button>
        </form>
        <div class="admin-actions">
            <form method="post" action="<?= e(url('/admin/feedback/' . (int) $item['id'] . '/unread')) ?>">
                <?= csrf_field() ?>
                <button type="submit" class="btn btn-secondary">Mark unread</button>
            </form>
            <form method="post" action="<?= e(url('/admin/feedback/' . (int) $item['id'] . '/delete')) ?>">
                <?= csrf_field() ?>
                <button type="submit" class="btn btn-secondary">Delete</button>
            </form>
        </div>
    </div>
</section>
