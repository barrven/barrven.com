<?php
declare(strict_types=1);

/**
 * @var list<array<string, mixed>> $keys
 * @var string|null                $newKey the plain key, shown only on the response that created it
 * @var string                     $error
 * @var string                     $done
 */
?>
<section class="admin-dashboard">
    <div class="admin-toolbar">
        <div>
            <p class="eyebrow"><a href="<?= e(url('/admin/feedback')) ?>">← Feedback</a></p>
            <h1 class="page-title">Feedback keys</h1>
        </div>
        <?= Core\View::render('admin', '_nav', ['active' => 'feedback']) ?>
    </div>

    <?php if ($done === 'revoked'): ?>
        <div class="alert alert-success" role="status">Key revoked. Apps using it can no longer send feedback.</div>
    <?php endif; ?>
    <?php if ($error !== ''): ?>
        <div class="alert alert-error" role="alert"><?= e($error) ?></div>
    <?php endif; ?>

    <?php if ($newKey !== null): ?>
        <div class="card">
            <h2>New key</h2>
            <p>Copy it now: it is not stored and can't be shown again. Put it in the app's build secrets, not in its source code.</p>
            <p><code id="new-key"><?= e($newKey) ?></code></p>
        </div>
    <?php endif; ?>

    <div class="card">
        <h2>Create a key</h2>
        <form method="post" action="<?= e(url('/admin/feedback/keys')) ?>" class="admin-search">
            <?= csrf_field() ?>
            <label for="label" class="muted">Label</label>
            <input class="input" id="label" name="label" maxlength="100" required placeholder="Basic PDF release">
            <label for="product" class="muted">Product</label>
            <input class="input" id="product" name="product" maxlength="100" required placeholder="Basic PDF">
            <button type="submit" class="btn">Create key</button>
        </form>
        <p class="muted">A key only works for its own product. The key itself is never stored, only a hash.</p>
    </div>

    <div class="card">
        <?php if ($keys === []): ?>
            <p class="muted">No keys yet. Feedback is refused until an app has one.</p>
        <?php else: ?>
            <div class="admin-table-wrap">
                <table class="admin-table">
                    <thead>
                        <tr><th>Label</th><th>Product</th><th>Key ends</th><th>Created</th><th>Last used</th><th></th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($keys as $k): ?>
                            <tr>
                                <td><?= e($k['label']) ?></td>
                                <td><?= e($k['product']) ?></td>
                                <td><code>…<?= e($k['key_hint']) ?></code></td>
                                <td><?= e(date('Y-m-d', (int) $k['created_at'])) ?></td>
                                <td><?= $k['last_used_at'] === null ? 'Never' : e(date('Y-m-d H:i', (int) $k['last_used_at'])) ?></td>
                                <td class="admin-actions">
                                    <?php if ($k['revoked_at'] !== null): ?>
                                        Revoked <?= e(date('Y-m-d', (int) $k['revoked_at'])) ?>
                                    <?php else: ?>
                                        <form method="post" action="<?= e(url('/admin/feedback/keys/' . (int) $k['id'] . '/revoke')) ?>">
                                            <?= csrf_field() ?>
                                            <button type="submit" class="btn btn-secondary">Revoke</button>
                                        </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</section>
