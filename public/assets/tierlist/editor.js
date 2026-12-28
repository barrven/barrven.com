// Tier List Maker: list editor. Ranks the list's media into S-D tiers;
// unranked media ("L") shows in the grid below the tiers.
(function () {
    'use strict';

    var root = document.getElementById('tierlistEditor');
    var API = root.dataset.apiBase;        // e.g. /tierlist/api/lists/3
    var FILE_BASE = root.dataset.fileBase; // e.g. /tierlist/files
    var MAX_FILES = parseInt(root.dataset.maxFiles, 10) || 500;
    var THUMB_BASE = root.dataset.thumbBase; // e.g. /tierlist/thumbs: small previews for the grids

    var VIDEO_EXTS = ['mp4', 'webm', 'ogv', 'ogg', 'mov'];

    // Media URLs per tier
    var tierArrays = { S: [], A: [], B: [], C: [], D: [], L: [] };

    // Uploaded file names by stored file name (files from before names were kept have none)
    var originalNames = {};

    // .tier-content containers, by tier letter
    var tierContents = {};

    // Viewer state
    var currentImageIndex = 0;
    var activeListKey = 'L';

    // Delete mode state
    var selectedFiles = [];
    var deleteMode = false;

    var viewer = document.getElementById('imageModal');
    var grid = document.querySelector('.image-grid');

    function fileName(url) {
        return url.substring(url.lastIndexOf('/') + 1);
    }

    // ---------------------------------------------------------------------
    // Server sync
    // ---------------------------------------------------------------------

    // Multi-instance sync: other tabs/devices signed in as the same user can
    // change this list, so poll for changes. The server answers with a tiny
    // "unchanged" reply unless the list's revision differs from lastRev.
    var POLL_MS = 5000;
    var lastRev = null;
    var savesInFlight = 0;
    var polling = false;

    async function saveState() {
        savesInFlight++;
        try {
            await site.postJson(API + '/tiers', { tierData: tierArrays });
        } catch (error) {
            console.error('Error saving tier data:', error);
            alert('Could not save your changes: ' + error.message);
        } finally {
            savesInFlight--;
        }
    }

    function sameMembers(a, b) {
        return a.length === b.length && a.slice().sort().join('|') === b.slice().sort().join('|');
    }

    // Applies tier data from the server. Returns true if anything visible changed.
    function applyServerState(data) {
        lastRev = data.rev || null;
        originalNames = data.names || {};

        // A Final Showdown or group vote started (here or in another tab): the list is locked
        if (data.room_url) {
            window.location.href = data.room_url;
            return true;
        }

        if (data.list_name && data.list_name !== listTitle.textContent) {
            document.title = document.title.replace(listTitle.textContent, data.list_name);
            listTitle.textContent = data.list_name;
        }

        var next = {};
        var changed = false;
        Object.keys(tierArrays).forEach(function (k) {
            next[k] = Array.isArray(data[k]) ? data[k].map(function (name) { return FILE_BASE + '/' + name; }) : [];
            if (!sameMembers(next[k], tierArrays[k])) changed = true;
        });
        // Order within a tier can differ from our local order after a move; ignore that.
        if (!changed) return false;

        var viewedUrl = viewer.hidden ? null : tierArrays[activeListKey][currentImageIndex];

        Object.keys(tierArrays).forEach(function (k) {
            tierArrays[k].length = 0;
            next[k].forEach(function (url) { tierArrays[k].push(url); });
        });

        selectedFiles = selectedFiles.filter(function (url) {
            return Object.keys(tierArrays).some(function (k) { return tierArrays[k].indexOf(url) !== -1; });
        });
        updateDeleteButtonLabel();

        populateImageGrid();
        populateTierRows();

        if (viewedUrl) {
            // Follow the open media to wherever it is now; close if it was deleted
            var found = Object.keys(tierArrays).some(function (k) {
                var idx = tierArrays[k].indexOf(viewedUrl);
                if (idx === -1) return false;
                activeListKey = k;
                currentImageIndex = idx;
                return true;
            });
            if (found) updateViewer(); else closeViewer();
        }
        return true;
    }

    async function pollForChanges() {
        // Don't fight the user mid-drag or mid-save; the next tick catches up
        if (polling || document.hidden || savesInFlight || draggedUrl) return;
        polling = true;
        try {
            var response = await site.fetch(API + '/tiers?rev=' + encodeURIComponent(lastRev || ''));
            var data = await response.json();
            if (!data.unchanged && !savesInFlight && !draggedUrl) applyServerState(data);
        } catch (error) {
            if (error.status === 404) window.location.href = '/tierlist';          // list deleted elsewhere
            else if (error.status === 401) window.location.href = '/account/login?next=' + encodeURIComponent(location.pathname); // signed out elsewhere
            // Anything else (offline, server hiccup): just try again next tick
        } finally {
            polling = false;
        }
    }

    async function loadState() {
        try {
            var response = await site.fetch(API + '/tiers');
            var data = await response.json();

            Object.keys(tierArrays).forEach(function (k) {
                tierArrays[k].length = 0;
                if (Array.isArray(data[k])) {
                    data[k].forEach(function (name) { tierArrays[k].push(FILE_BASE + '/' + name); });
                }
            });
            lastRev = data.rev || null;
            originalNames = data.names || {};
            if (data.room_url) {
                window.location.href = data.room_url;
                return;
            }
        } catch (error) {
            console.error('Error loading tier data:', error);
            alert('Could not load this list: ' + error.message);
        }

        populateImageGrid();
        populateTierRows();
    }

    function moveImageToTier(url, targetTierKey) {
        Object.keys(tierArrays).forEach(function (key) {
            var idx = tierArrays[key].indexOf(url);
            if (idx !== -1) tierArrays[key].splice(idx, 1);
        });

        tierArrays[targetTierKey].push(url);

        saveState();
        populateImageGrid();
        populateTierRows();
    }

    async function resetTierData() {
        if (!confirm('Are you sure you want to reset all tier data? This action cannot be undone.')) return;

        try {
            await site.postJson(API + '/tiers/reset');
        } catch (error) {
            alert('Could not reset tiers: ' + error.message);
        }
        loadState();
    }

    // ---------------------------------------------------------------------
    // Rendering
    // ---------------------------------------------------------------------

    // preview: load the small preview, as the grids and tiers do (the full file is loaded when the media is opened in the viewer).
    // isThumbnail only picks the CSS class (tier rows vs the unranked grid).
    // The server answers 404 for a file it can't make a preview of (no ffmpeg for a video, an unreadable image):
    // an image then falls back to the full file, a video to loading its first frame itself.
    function createMediaElement(url, isThumbnail, preview) {
        var ext = url.split('.').pop().toLowerCase();
        var thumbUrl = THUMB_BASE + '/' + fileName(url);
        var el;

        if (VIDEO_EXTS.indexOf(ext) !== -1) {
            el = document.createElement('video');
            el.src = url;
            el.muted = true;
            el.loop = true;
            el.playsInline = true;
            if (preview) {
                el.preload = 'none';
                el._whenNear = function () {
                    el.poster = thumbUrl;
                    var probe = new Image();
                    probe.onerror = function () { el.preload = 'metadata'; el.load(); };
                    probe.src = thumbUrl;
                };
                if (nearScreen) nearScreen.observe(el); else el._whenNear();
            } else {
                el.preload = 'metadata';
            }
        } else {
            el = document.createElement('img');
            el.alt = '';
            el.loading = 'lazy';
            if (preview) {
                el.addEventListener('error', function () { el.src = url; }, { once: true });
                el.src = thumbUrl;
            } else {
                el.src = url;
            }
        }

        el.classList.add(isThumbnail ? 'thumbnail' : 'grid-image');
        return el;
    }

    // ---------------------------------------------------------------------
    // Drag and drop (content grid <-> tiers, tier <-> tier)
    // ---------------------------------------------------------------------

    var draggedUrl = null;

    function makeDraggable(media, url) {
        media.draggable = true;
        media.addEventListener('dragstart', function (event) {
            draggedUrl = url;
            event.dataTransfer.effectAllowed = 'move';
            event.dataTransfer.setData('text/plain', url);
            media.classList.add('dragging');
        });
        media.addEventListener('dragend', function () {
            draggedUrl = null;
            media.classList.remove('dragging');
            document.querySelectorAll('.drag-over').forEach(function (el) { el.classList.remove('drag-over'); });
        });
    }

    function makeDropZone(zone, tierKey) {
        zone.addEventListener('dragover', function (event) {
            if (!draggedUrl) return;
            event.preventDefault();
            event.dataTransfer.dropEffect = 'move';
            zone.classList.add('drag-over');
        });
        zone.addEventListener('dragleave', function (event) {
            if (!zone.contains(event.relatedTarget)) zone.classList.remove('drag-over');
        });
        zone.addEventListener('drop', function (event) {
            if (!draggedUrl) return;
            event.preventDefault();
            zone.classList.remove('drag-over');
            var url = draggedUrl;
            draggedUrl = null;
            if (tierArrays[tierKey].indexOf(url) !== -1) return;
            moveImageToTier(url, tierKey);
            if (!viewer.hidden) updateViewer();
        });
    }

    // "How many are left to rate": the unranked ones (tier L), out of the whole list.
    var counterEl = document.getElementById('fileCounter');

    function updateCounter() {
        var unranked = tierArrays.L.length;
        var total = Object.keys(tierArrays).reduce(function (sum, k) { return sum + tierArrays[k].length; }, 0);
        var text;
        if (total === 0) {
            text = 'No files yet. Use "Add files" to upload some.';
        } else if (unranked === 0) {
            text = 'All ' + total + ' ranked.';
        } else {
            text = unranked + ' left to rate \u00b7 ' + (total - unranked) + ' of ' + total + ' ranked';
        }
        if (total >= MAX_FILES * 0.9) text += ' \u00b7 limit ' + MAX_FILES + ' files';
        counterEl.textContent = text;
    }

    // Long lists: images use the browser's own lazy loading (the grid cells have a fixed size, so nothing jumps).
    // A video's preview is only asked for once it is near the screen.
    var nearScreen = 'IntersectionObserver' in window ? new IntersectionObserver(function (entries) {
        entries.forEach(function (entry) {
            if (!entry.isIntersecting) return;
            nearScreen.unobserve(entry.target);
            if (entry.target._whenNear) entry.target._whenNear();
        });
    }, { rootMargin: '400px' }) : null;

    function clearMedia(container) {
        if (nearScreen) container.querySelectorAll('video').forEach(function (v) { nearScreen.unobserve(v); });
        container.innerHTML = '';
    }

    function populateTierRows() {
        ['S', 'A', 'B', 'C', 'D'].forEach(function (letter) {
            var container = tierContents[letter];
            clearMedia(container);

            tierArrays[letter].forEach(function (url, index) {
                var media = createMediaElement(url, true, true);
                if (deleteMode) {
                    if (selectedFiles.indexOf(url) !== -1) media.classList.add('gi-delete-selected');
                    media.addEventListener('click', function () { toggleDeleteSelection(url, media); });
                } else {
                    media.addEventListener('click', function () {
                        activeListKey = letter;
                        currentImageIndex = index;
                        showViewerWithMedia(url);
                    });
                    makeDraggable(media, url);
                }
                container.appendChild(media);
            });
        });
    }

    function populateImageGrid() {
        clearMedia(grid);

        tierArrays.L.forEach(function (url, index) {
            var media = createMediaElement(url, false, true);

            if (deleteMode) {
                if (selectedFiles.indexOf(url) !== -1) media.classList.add('gi-delete-selected');
                media.addEventListener('click', function () { toggleDeleteSelection(url, media); });
            } else {
                media.addEventListener('click', function () {
                    activeListKey = 'L';
                    currentImageIndex = index;
                    showViewerWithMedia(url);
                });
                makeDraggable(media, url);
            }

            grid.appendChild(media);
        });

        updateCounter();
    }

    // ---------------------------------------------------------------------
    // Media viewer
    // ---------------------------------------------------------------------

    function showViewerWithMedia(url) {
        var container = document.getElementById('modalMediaContainer');
        container.innerHTML = '';

        var media = createMediaElement(url, false, false);
        if (media.tagName === 'VIDEO') {
            media.controls = true;
            media.autoplay = true;
            media.muted = false;
        }

        container.appendChild(media);
        var label = document.getElementById('viewerFileName');
        label.textContent = originalNames[fileName(url)] || '';
        label.hidden = label.textContent === '';
        viewer.hidden = false;
    }

    function closeViewer() {
        var video = viewer.querySelector('video');
        if (video) video.pause();
        viewer.hidden = true;
    }

    function updateViewer() {
        var list = tierArrays[activeListKey];
        if (!list.length) {
            closeViewer();
            return;
        }
        // The index can run past the end after moving an image to another tier
        if (currentImageIndex >= list.length) currentImageIndex = list.length - 1;
        showViewerWithMedia(list[currentImageIndex]);
    }

    function step(delta) {
        var list = tierArrays[activeListKey];
        if (!list.length) return;
        currentImageIndex = (currentImageIndex + delta + list.length) % list.length;
        updateViewer();
    }

    // ---------------------------------------------------------------------
    // Add / delete files
    // ---------------------------------------------------------------------

    var addDialog = document.getElementById('addFilesDialog');
    var addForm = document.getElementById('addFilesForm');
    var addError = addForm.querySelector('[data-form-error]');
    var editModeTxt = document.getElementById('editModeTxt');
    var exitDeleteBtn = document.getElementById('exitDeleteModeBtn');
    var deleteSelectedBtn = document.getElementById('deleteSelectedFilesBtn');

    addForm.addEventListener('submit', async function (event) {
        event.preventDefault();
        var submit = addForm.querySelector('button[type="submit"]');
        submit.disabled = true;
        addError.hidden = true;

        var label = submit.textContent;
        try {
            var files = addForm.querySelector('input[type="file"]').files;
            var have = Object.keys(tierArrays).reduce(function (sum, k) { return sum + tierArrays[k].length; }, 0);
            if (have + files.length > MAX_FILES) {
                throw new Error('A list can hold ' + MAX_FILES + ' files. This one has ' + have + ', so you can add ' + Math.max(0, MAX_FILES - have) + ' more.');
            }
            var result = await tierUpload.run(files, {
                first: sendBatch,
                next: sendBatch,
                progress: function (sent, total) { submit.textContent = 'Uploaded ' + sent + ' of ' + total + '...'; }
            });
            if (result.skipped.length > 0) {
                alert('Added ' + result.uploaded.length + ' file(s). Skipped ' + result.skipped.length +
                    (result.limit_reached ? ' because the list is full (' + MAX_FILES + ' files) or were not a supported type:\n' : ' that were not a supported image or video type:\n') + result.skipped.join('\n'));
            }
            window.location.reload();
        } catch (err) {
            var done = err.uploaded ? err.uploaded.length : 0;
            addError.textContent = done > 0
                ? err.message + ' (' + done + ' file(s) were added before this; the page will show them when you close this.)'
                : err.message;
            addError.hidden = false;
            submit.disabled = false;
            submit.textContent = label;
        }
    });

    async function sendBatch(batch) {
        var response = await site.fetch(API + '/files', { method: 'POST', body: tierUpload.formData(batch) });
        return response.json();
    }

    function updateDeleteButtonLabel() {
        deleteSelectedBtn.textContent = selectedFiles.length ? 'Delete (' + selectedFiles.length + ')' : 'Delete';
    }

    function toggleDeleteSelection(url, media) {
        var idx = selectedFiles.indexOf(url);
        if (idx === -1) {
            selectedFiles.push(url);
            media.classList.add('gi-delete-selected');
        } else {
            selectedFiles.splice(idx, 1);
            media.classList.remove('gi-delete-selected');
        }
        updateDeleteButtonLabel();
    }

    function setDeleteMode(on) {
        deleteMode = on;
        selectedFiles.length = 0;
        updateDeleteButtonLabel();
        editModeTxt.hidden = !on;
        exitDeleteBtn.hidden = !on;
        deleteSelectedBtn.hidden = !on;
        grid.classList.toggle('delete-mode', on);
        document.querySelector('.tier-list').classList.toggle('delete-mode', on);
        populateImageGrid();
        populateTierRows();
    }

    async function deleteSelectedFiles() {
        if (selectedFiles.length === 0) return;
        if (!confirm('Are you sure you want to delete ' + selectedFiles.length + ' file(s)?')) return;

        try {
            await site.postJson(API + '/files/delete', { filenames: selectedFiles.map(fileName) });
        } catch (error) {
            alert('Failed to delete files: ' + error.message);
            return;
        }

        setDeleteMode(false);
        loadState();
    }

    // ---------------------------------------------------------------------
    // Wiring
    // ---------------------------------------------------------------------

    ['S', 'A', 'B', 'C', 'D'].forEach(function (letter) {
        tierContents[letter] = document.querySelector('.tier-row.tier-' + letter.toLowerCase() + ' .tier-content');
        makeDropZone(tierContents[letter], letter);
    });
    makeDropZone(document.querySelector('.image-grid-section'), 'L');

    var listTitle = document.getElementById('listTitle');

    document.getElementById('showdownBtn').addEventListener('click', async function () {
        var count = tierArrays.S.length;
        if (count < 2) {
            alert('Put at least 2 items in the S tier to start a Final Showdown.');
            return;
        }
        if (!confirm('Start a Final Showdown with the ' + count + ' items in S tier? ' +
            'The list is locked from editing until it ends.')) return;

        try {
            var result = await site.postJson(API + '/showdown/start');
            window.location.href = result.url;
        } catch (error) {
            alert(error.message);
        }
    });

    // Group vote: pick what to vote on, then open the room
    var voteDialog = document.getElementById('groupVoteDialog');
    var voteForm = document.getElementById('groupVoteForm');
    var voteFormError = voteForm.querySelector('[data-form-error]');

    document.getElementById('groupVoteBtn').addEventListener('click', function () {
        var unranked = tierArrays.L.length;
        var total = Object.keys(tierArrays).reduce(function (sum, k) { return sum + tierArrays[k].length; }, 0);
        if (total === 0) {
            alert('Add some files to the list first.');
            return;
        }
        document.getElementById('scopeUnranked').textContent = 'Unranked items (' + unranked + ')';
        document.getElementById('scopeAll').textContent = 'Every item (' + total + ')';
        var scope = voteForm.elements.scope;
        scope[0].disabled = unranked === 0;
        scope.value = unranked === 0 ? 'all' : 'unranked';
        voteFormError.hidden = true;
        site.dialog.open(voteDialog);
    });

    voteForm.addEventListener('submit', async function (event) {
        event.preventDefault();
        var submit = voteForm.querySelector('button[type="submit"]');
        submit.disabled = true;
        voteFormError.hidden = true;
        try {
            var result = await site.postJson(API + '/vote/start', { scope: voteForm.elements.scope.value });
            window.location.href = result.url;
        } catch (error) {
            voteFormError.textContent = error.message;
            voteFormError.hidden = false;
            submit.disabled = false;
        }
    });

    document.getElementById('resetBtn').addEventListener('click', resetTierData);
    document.getElementById('addFilesBtn').addEventListener('click', function () {
        addError.hidden = true;
        site.dialog.open(addDialog);
    });
    document.getElementById('deleteModeBtn').addEventListener('click', function () { setDeleteMode(true); });
    exitDeleteBtn.addEventListener('click', function () { setDeleteMode(false); });
    deleteSelectedBtn.addEventListener('click', deleteSelectedFiles);

    document.getElementById('prevBtn').addEventListener('click', function () { step(-1); });
    document.getElementById('nextBtn').addEventListener('click', function () { step(1); });

    document.querySelectorAll('.tier-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var tier = btn.dataset.tier;
            var url = tierArrays[activeListKey][currentImageIndex];
            if (!url || tierArrays[tier].indexOf(url) !== -1) return;

            moveImageToTier(url, tier);
            updateViewer();
        });
    });

    document.getElementById('viewerCloseBtn').addEventListener('click', closeViewer);

    // A tap on the empty space around the media closes it, not only on the
    // viewer's own backdrop: on phones the media box fills most of the screen.
    viewer.addEventListener('click', function (event) {
        var t = event.target;
        if (t === viewer || t.classList.contains('media-viewer-content') ||
            t.classList.contains('media-viewer-stage') || t.id === 'modalMediaContainer') {
            closeViewer();
        }
    });

    document.addEventListener('keydown', function (event) {
        if (viewer.hidden) return;
        if (event.key === 'ArrowLeft') step(-1);
        if (event.key === 'ArrowRight') step(1);
        if (event.key === 'Escape') closeViewer();
    });

    loadState();
    setInterval(pollForChanges, POLL_MS);
    document.addEventListener('visibilitychange', function () {
        if (!document.hidden) pollForChanges();
    });
})();
