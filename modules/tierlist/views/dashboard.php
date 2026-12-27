<?php
declare(strict_types=1);

/**
 * @var array{id: int, username: string} $user
 * @var list<array{list_id: int, list_name: string}> $lists
 */
?>
<div class="tierlist-dashboard">
    <div class="tierlist-toolbar">
        <div>
            <p class="eyebrow">Tier List Maker</p>
            <h1 class="page-title">Your lists</h1>
        </div>
        <form method="post" action="<?= e(url('/account/logout')) ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="next" value="/tierlist">
            <button type="submit" class="btn btn-secondary btn-sm">Log out <?= e($user['username']) ?></button>
        </form>
    </div>

    <div class="btn-row">
        <button type="button" class="btn" id="newListBtn">New list</button>
        <a class="btn btn-secondary" href="<?= e(url('/tierlist/join')) ?>">Join a room</a>
    </div>

    <div class="lists-panel card">
        <?php if ($lists === []): ?>
            <p>You have no tier lists yet. Create one to get started!</p>
        <?php endif; ?>

        <?php foreach ($lists as $list): ?>
            <div class="list-row">
                <a class="list-name" href="<?= e(url('/tierlist/lists/' . (int) $list['list_id'])) ?>" title="<?= e($list['list_name']) ?>"><?= e($list['list_name']) ?></a>
                <div class="btn-row">
                    <button type="button" class="btn btn-secondary btn-sm btn-icon" data-rename-list
                            data-list-id="<?= (int) $list['list_id'] ?>"
                            data-list-name="<?= e($list['list_name']) ?>"
                            aria-label="Rename <?= e($list['list_name']) ?>" title="Rename">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 20h9"/><path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4Z"/></svg>
                    </button>
                    <button type="button" class="btn btn-danger btn-sm btn-icon" data-delete-list
                            data-list-id="<?= (int) $list['list_id'] ?>"
                            data-list-name="<?= e($list['list_name']) ?>"
                            aria-label="Delete <?= e($list['list_name']) ?>" title="Delete">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 6h18"/><path d="M8 6V4h8v2"/><path d="M19 6l-1 14H6L5 6"/><path d="M10 11v6"/><path d="M14 11v6"/></svg>
                    </button>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
</div>

<div class="dialog-overlay" id="newListDialog" hidden>
    <div class="dialog" role="dialog" aria-modal="true" aria-labelledby="newListTitle">
        <div class="dialog-header">
            <h2 id="newListTitle">Create new tier list</h2>
            <button type="button" class="dialog-close" data-close-dialog aria-label="Close">&times;</button>
        </div>
        <form id="createListForm" enctype="multipart/form-data" data-max-files="<?= e(\Modules\Tierlist\Store::MAX_FILES_PER_LIST) ?>">
            <div class="field">
                <label for="listName">List name</label>
                <input class="input" type="text" id="listName" name="listName" maxlength="100" required>
            </div>
            <div class="field">
                <label for="filesInput">Images or videos (optional)</label>
                <input class="input" type="file" id="filesInput" name="filesInput[]" accept="image/*,video/*" multiple>
                <span class="hint">JPEG, PNG, GIF, WebP, AVIF, BMP, MP4, WebM, MOV or Ogg. Up to <?= e(\Modules\Tierlist\Store::MAX_FILES_PER_LIST) ?> files in a list.</span>
            </div>
            <p class="alert alert-error" data-form-error hidden></p>
            <button type="submit" class="btn btn-block">Save</button>
        </form>
    </div>
</div>

<div class="dialog-overlay" id="renameDialog" hidden>
    <div class="dialog" role="dialog" aria-modal="true" aria-labelledby="renameTitle">
        <div class="dialog-header">
            <h2 id="renameTitle">Rename list</h2>
            <button type="button" class="dialog-close" data-close-dialog aria-label="Close">&times;</button>
        </div>
        <form id="renameForm">
            <div class="field">
                <label for="renameInput">List name</label>
                <input class="input" type="text" id="renameInput" maxlength="100" required>
            </div>
            <p class="alert alert-error" data-form-error hidden></p>
            <button type="submit" class="btn btn-block">Save</button>
        </form>
    </div>
</div>
