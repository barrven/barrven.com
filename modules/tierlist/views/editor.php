<?php
declare(strict_types=1);

/**
 * @var array{id: int, username: string} $user
 * @var array{list_id: int, list_name: string} $list
 * @var array{top: list<array>, others: list<array>}|null $results  latest Final Showdown results
 */
$listId = (int) $list['list_id'];
?>
<div class="tierlist-editor" id="tierlistEditor"
     data-api-base="<?= e(url('/tierlist/api/lists/' . $listId)) ?>"
     data-file-base="<?= e(url('/tierlist/files')) ?>"
     data-thumb-base="<?= e(url('/tierlist/thumbs')) ?>"
     data-max-files="<?= e(\Modules\Tierlist\Store::MAX_FILES_PER_LIST) ?>">

    <p class="eyebrow">Tier List Maker</p>

    <?php if ($results !== null): ?>
        <?= \Core\View::render('tierlist', '_results', ['results' => $results, 'fileBase' => url('/tierlist/files')]) ?>
    <?php endif; ?>

    <div class="tierlist-toolbar">
        <div>
            <h1 class="page-title" id="listTitle"><?= e($list['list_name']) ?></h1>
        </div>
        <div class="btn-row">
            <button type="button" id="showdownBtn" class="btn btn-sm silver-shimmer">Final Showdown</button>
            <button type="button" id="renameBtn" class="btn btn-secondary btn-sm">Rename list</button>
            <button type="button" id="resetBtn" class="btn btn-secondary btn-sm">Reset tiers</button>
            <a class="btn btn-secondary btn-sm" href="<?= e(url('/tierlist')) ?>">Back to <?= e($user['username']) ?>'s lists</a>
        </div>
    </div>

    <div class="tier-list">
        <?php foreach (['S', 'A', 'B', 'C', 'D'] as $tier): ?>
            <div class="tier-row tier-<?= strtolower($tier) ?>">
                <div class="tier-label"><?= $tier ?></div>
                <div class="tier-content"></div>
            </div>
        <?php endforeach; ?>
    </div>

    <h2>Content</h2>
    <p class="file-counter" id="fileCounter" aria-live="polite"></p>
    <div class="btn-row file-controls">
        <button type="button" id="addFilesBtn" class="btn">Add files</button>
        <button type="button" id="deleteModeBtn" class="btn btn-secondary">Delete files</button>
        <p id="editModeTxt" class="muted" hidden>Select items to delete...</p>
        <div class="btn-row delete-mode-actions">
            <button type="button" id="exitDeleteModeBtn" class="btn btn-secondary" hidden>Cancel</button>
            <button type="button" id="deleteSelectedFilesBtn" class="btn btn-danger" hidden>Delete</button>
        </div>
    </div>

    <!-- Unranked media -->
    <div class="image-grid-section card">
        <div class="image-grid"></div>
    </div>
</div>

<!-- Image/video viewer -->
<div id="imageModal" class="media-viewer" hidden>
    <button type="button" class="viewer-btn viewer-close" id="viewerCloseBtn" aria-label="Close">
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg>
    </button>

    <div class="media-viewer-content">
        <div class="media-viewer-stage">
            <div id="modalMediaContainer"></div>

            <button type="button" class="viewer-btn nav-btn prev-btn" id="prevBtn" aria-label="Previous">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M15 5l-7 7 7 7"/></svg>
            </button>
            <button type="button" class="viewer-btn nav-btn next-btn" id="nextBtn" aria-label="Next">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 5l7 7-7 7"/></svg>
            </button>
        </div>

        <p class="media-viewer-name" id="viewerFileName" hidden></p>

        <div class="tier-buttons">
            <?php foreach (['S', 'A', 'B', 'C', 'D'] as $tier): ?>
                <button type="button" class="tier-btn tier-<?= strtolower($tier) ?>" data-tier="<?= $tier ?>"><?= $tier ?></button>
            <?php endforeach; ?>
            <button type="button" class="tier-btn tier-l" data-tier="L">None</button>
        </div>
    </div>
</div>

<!-- Rename list dialog -->
<div class="dialog-overlay" id="renameDialog" hidden>
    <div class="dialog" role="dialog" aria-modal="true" aria-labelledby="renameTitle">
        <div class="dialog-header">
            <h2 id="renameTitle">Rename list</h2>
            <button type="button" class="dialog-close" data-close-dialog aria-label="Close">&times;</button>
        </div>
        <form id="renameForm">
            <div class="field">
                <label for="renameInput">List name</label>
                <input class="input" type="text" id="renameInput" maxlength="100" required value="<?= e($list['list_name']) ?>">
            </div>
            <p class="alert alert-error" data-form-error hidden></p>
            <button type="submit" class="btn btn-block">Save</button>
        </form>
    </div>
</div>

<!-- Add files dialog -->
<div class="dialog-overlay" id="addFilesDialog" hidden>
    <div class="dialog" role="dialog" aria-modal="true" aria-labelledby="addFilesTitle">
        <div class="dialog-header">
            <h2 id="addFilesTitle">Add files to <?= e($list['list_name']) ?></h2>
            <button type="button" class="dialog-close" data-close-dialog aria-label="Close">&times;</button>
        </div>
        <form id="addFilesForm" enctype="multipart/form-data">
            <div class="field">
                <label for="filesInput">Images or videos</label>
                <input class="input" type="file" id="filesInput" name="filesInput[]" accept="image/*,video/*" multiple required>
                <span class="hint">JPEG, PNG, GIF, WebP, AVIF, BMP, MP4, WebM, MOV or Ogg. Up to <?= e(\Modules\Tierlist\Store::MAX_FILES_PER_LIST) ?> files in a list.</span>
            </div>
            <p class="alert alert-error" data-form-error hidden></p>
            <button type="submit" class="btn btn-block">Save</button>
        </form>
    </div>
</div>
