// Tier List Maker: dashboard (create and delete lists).
(function () {
    'use strict';

    var dialogEl = document.getElementById('newListDialog');
    var form = document.getElementById('createListForm');
    var formError = form.querySelector('[data-form-error]');
    var renameDialog = document.getElementById('renameDialog');
    var renameForm = document.getElementById('renameForm');
    var renameInput = document.getElementById('renameInput');
    var renameError = renameForm.querySelector('[data-form-error]');
    var renameId = null;
    var MAX_FILES = parseInt(form.dataset.maxFiles, 10) || 500;

    function showError(message) {
        formError.textContent = message;
        formError.hidden = false;
    }

    document.getElementById('newListBtn').addEventListener('click', function () {
        formError.hidden = true;
        site.dialog.open(dialogEl);
    });

    form.addEventListener('submit', async function (event) {
        event.preventDefault();
        var submit = form.querySelector('button[type="submit"]');
        submit.disabled = true;
        formError.hidden = true;

        var label = submit.textContent;
        var listName = new FormData(form).get('listName');
        var created = false;
        try {
            var picked = form.querySelector('input[type="file"]').files.length;
            if (picked > MAX_FILES) {
                throw new Error('A list can hold ' + MAX_FILES + ' files, and ' + picked + ' are selected.');
            }
            var result = await tierUpload.run(form.querySelector('input[type="file"]').files, {
                first: async function (batch) {
                    var response = await site.fetch('/tierlist/api/lists', { method: 'POST', body: tierUpload.formData(batch, { listName: listName }) });
                    created = true;
                    return response.json();
                },
                next: async function (batch, first) {
                    var response = await site.fetch('/tierlist/api/lists/' + first.list_id + '/files', { method: 'POST', body: tierUpload.formData(batch) });
                    return response.json();
                },
                progress: function (sent, total) { submit.textContent = 'Uploaded ' + sent + ' of ' + total + '...'; }
            });

            if (result.skipped.length > 0) {
                alert('Created "' + listName + '".\n' +
                    'Uploaded ' + result.uploaded.length + ' file(s); skipped ' + result.skipped.length +
                    (result.limit_reached ? ' over the ' + MAX_FILES + '-file limit or not a supported type:\n' : ' that were not a supported image or video type:\n') + result.skipped.join('\n'));
            }
            window.location.reload();
        } catch (err) {
            if (created) {
                // The list exists, with the files that got through: show it rather than make a second one
                alert('Created "' + listName + '" but the upload stopped after ' + (err.uploaded ? err.uploaded.length : 0) +
                    ' file(s): ' + err.message + '\nOpen the list and add the rest.');
                window.location.reload();
                return;
            }
            showError(err.message);
            submit.disabled = false;
            submit.textContent = label;
        }
    });

    // Multi-instance sync: if lists are created, renamed or deleted from another
    // tab or device, reload to show them (unless the user is mid-way through the
    // "new list" dialog, in which case wait so their input isn't lost).
    var lastRev = null;
    var busy = false;

    async function pollForChanges() {
        if (busy || document.hidden || !dialogEl.hidden || !renameDialog.hidden) return;
        busy = true;
        try {
            var response = await site.fetch('/tierlist/api/lists?rev=' + encodeURIComponent(lastRev || ''));
            var data = await response.json();
            if (data.unchanged) return;
            if (lastRev !== null && dialogEl.hidden && renameDialog.hidden) {
                window.location.reload();
                return;
            }
            lastRev = data.rev;   // first poll just records the starting point
        } catch (err) {
            if (err.status === 401) window.location.href = '/account/login?next=%2Ftierlist';
        } finally {
            busy = false;
        }
    }

    pollForChanges();
    setInterval(pollForChanges, 5000);
    document.addEventListener('visibilitychange', function () {
        if (!document.hidden) pollForChanges();
    });

    document.querySelectorAll('[data-rename-list]').forEach(function (button) {
        button.addEventListener('click', function () {
            renameId = button.dataset.listId;
            renameInput.value = button.dataset.listName;
            renameError.hidden = true;
            site.dialog.open(renameDialog);
            renameInput.select();
        });
    });

    renameForm.addEventListener('submit', async function (event) {
        event.preventDefault();
        var submit = renameForm.querySelector('button[type="submit"]');
        submit.disabled = true;
        renameError.hidden = true;
        try {
            await site.postJson('/tierlist/api/lists/' + renameId + '/rename', { listName: renameInput.value });
            window.location.reload();
        } catch (err) {
            renameError.textContent = err.message;
            renameError.hidden = false;
            submit.disabled = false;
        }
    });

    document.querySelectorAll('[data-delete-list]').forEach(function (button) {
        button.addEventListener('click', async function () {
            var listName = button.dataset.listName;
            if (!confirm('Are you sure you want to delete "' + listName + '"?')) return;

            try {
                await site.postJson('/tierlist/api/lists/' + button.dataset.listId + '/delete');
                button.closest('.list-row').remove();
            } catch (err) {
                alert('Failed to delete: ' + err.message);
            }
        });
    });
})();
