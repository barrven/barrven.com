<?php
declare(strict_types=1);

/**
 * @var array{id: int, username: string} $user
 * @var array{list_id: int, list_name: string} $list
 * @var array{top: list<array>, others: list<array>}|null $results  latest Final Showdown results
 * @var string|null $shareToken  the list's share link token, null when it isn't shared
 * @var string|null $voteCode  room code of the latest finished group vote
 */
$listId = (int) $list['list_id'];
?>
<div class="tierlist-editor" id="tierlistEditor"
     data-api-base="<?= e(url('/tierlist/api/lists/' . $listId)) ?>"
     data-file-base="<?= e(url('/tierlist/files')) ?>"
     data-thumb-base="<?= e(url('/tierlist/thumbs')) ?>"
     data-max-files="<?= e(\Modules\Tierlist\Store::MAX_FILES_PER_LIST) ?>">

    <div class="editor-head">
        <a class="btn btn-icon" href="<?= e(url('/tierlist')) ?>"
           aria-label="Back to <?= e($user['username']) ?>'s lists" title="Back to <?= e($user['username']) ?>'s lists">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M19 12H5"/><path d="M12 19l-7-7 7-7"/></svg>
        </a>
        <h1 class="page-title" id="listTitle"><?= e($list['list_name']) ?></h1>
    </div>

    <?php if ($results !== null): ?>
        <?= \Core\View::render('tierlist', '_results', ['results' => $results, 'fileBase' => url('/tierlist/files')]) ?>
    <?php endif; ?>

    <div class="tierlist-toolbar">
        <h2 class="tiers-title">Tiers</h2>
        <div class="btn-row">
            <?php if ($voteCode !== null): ?>
                <a class="btn btn-secondary btn-sm" href="<?= e(url('/tierlist/vote/' . $voteCode)) ?>">Last vote results</a>
            <?php endif; ?>
            <button type="button" id="shareBtn" class="btn btn-secondary btn-sm">Share</button>
            <button type="button" id="groupVoteBtn" class="btn btn-sm">Group vote</button>
            <button type="button" id="showdownBtn" class="btn btn-sm silver-shimmer">Final Showdown</button>
            <button type="button" id="resetBtn" class="btn btn-secondary btn-sm">Reset tiers</button>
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

<!-- Share dialog -->
<div class="dialog-overlay" id="shareDialog" data-share-path="<?= e($shareToken === null ? '' : url('/tierlist/shared/' . $shareToken)) ?>" hidden>
    <div class="dialog" role="dialog" aria-modal="true" aria-labelledby="shareTitle">
        <div class="dialog-header">
            <h2 id="shareTitle">Share this list</h2>
            <button type="button" class="dialog-close" data-close-dialog aria-label="Close">&times;</button>
        </div>
        <div id="shareOff">
            <p class="muted">Create a link that lets anyone who has it view this list and its images and videos, without signing in. They can't change anything, and you can turn the link off at any time.</p>
            <button type="button" class="btn btn-block" id="shareStartBtn">Create link</button>
        </div>
        <div id="shareOn" hidden>
            <p class="muted">Anyone with this link can view the list, but not change it. They always see your latest version.</p>
            <div class="field">
                <label for="shareUrl">Link</label>
                <input class="input" type="text" id="shareUrl" readonly>
            </div>
            <div class="btn-row">
                <button type="button" class="btn" id="shareCopyBtn" aria-live="polite">Copy link</button>
                <a class="btn btn-secondary" id="shareOpenLink" target="_blank" rel="noopener">Open</a>
                <button type="button" class="btn btn-danger" id="shareStopBtn">Stop sharing</button>
            </div>
        </div>
        <p class="alert alert-error" data-form-error hidden></p>
    </div>
</div>

<!-- Group vote dialog -->
<div class="dialog-overlay" id="groupVoteDialog" hidden>
    <div class="dialog" role="dialog" aria-modal="true" aria-labelledby="groupVoteTitle">
        <div class="dialog-header">
            <h2 id="groupVoteTitle">Start a group vote</h2>
            <button type="button" class="dialog-close" data-close-dialog aria-label="Close">&times;</button>
        </div>
        <form id="groupVoteForm">
            <p class="muted">You get a room code to share. Everyone votes on the same item at the same time, and when you finish the vote, the items move to the tiers the group chose. The list is locked from editing until then.</p>
            <fieldset class="vote-scope">
                <legend>What to vote on</legend>
                <label><input type="radio" name="scope" value="unranked"> <span id="scopeUnranked">Unranked items</span></label>
                <label><input type="radio" name="scope" value="all"> <span id="scopeAll">Every item</span></label>
            </fieldset>
            <p class="alert alert-error" data-form-error hidden></p>
            <button type="submit" class="btn btn-block">Open the room</button>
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
