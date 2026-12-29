// Tier List Maker: the editor's Share dialog. Turns a list's view-only link
// on and off, and copies it.
(function () {
    'use strict';

    var API = document.getElementById('tierlistEditor').dataset.apiBase;
    var overlay = document.getElementById('shareDialog');
    var offPanel = document.getElementById('shareOff');
    var onPanel = document.getElementById('shareOn');
    var input = document.getElementById('shareUrl');
    var openLink = document.getElementById('shareOpenLink');
    var copyBtn = document.getElementById('shareCopyBtn');
    var errorBox = overlay.querySelector('[data-form-error]');
    var copyTimer = null;

    // path is the link's site path, or '' when the list isn't shared
    function render(path) {
        offPanel.hidden = path !== '';
        onPanel.hidden = path === '';
        input.value = path === '' ? '' : window.location.origin + path;
        openLink.href = path;
        errorBox.hidden = true;
        copyLabel('Copy link');
    }

    function copyLabel(text) {
        clearTimeout(copyTimer);
        copyBtn.textContent = text;
    }

    function copied(ok) {
        copyLabel(ok ? 'Copied' : 'Press Ctrl+C to copy');
        copyTimer = setTimeout(function () { copyLabel('Copy link'); }, 2500);
    }

    // For browsers without the clipboard API, and pages not served over HTTPS
    function copyBySelection() {
        input.focus();
        input.select();
        var ok = false;
        try { ok = document.execCommand('copy'); } catch (error) { /* the link stays selected */ }
        copied(ok);
    }

    async function send(button, path, done) {
        button.disabled = true;
        errorBox.hidden = true;
        try {
            done(await site.postJson(API + path));
        } catch (error) {
            errorBox.textContent = error.message;
            errorBox.hidden = false;
        } finally {
            button.disabled = false;
        }
    }

    document.getElementById('shareBtn').addEventListener('click', function () {
        errorBox.hidden = true;
        site.dialog.open(overlay);
    });

    document.getElementById('shareStartBtn').addEventListener('click', function () {
        send(this, '/share', function (result) {
            render(result.url);
            copyBtn.focus();
        });
    });

    document.getElementById('shareStopBtn').addEventListener('click', function () {
        if (!confirm('Stop sharing this list? The current link will stop working, and sharing again makes a new one.')) return;
        send(this, '/share/stop', function () { render(''); });
    });

    copyBtn.addEventListener('click', function () {
        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(input.value).then(function () { copied(true); }, copyBySelection);
        } else {
            copyBySelection();
        }
    });

    input.addEventListener('focus', function () { input.select(); });

    render(overlay.dataset.sharePath);
})();
