// Tier List Maker: what the Final Showdown and group vote pages share.
(function () {
    'use strict';

    var VIDEO_EXTS = ['mp4', 'webm', 'ogv', 'ogg', 'mov'];
    var POLL_MS = 2500;

    function isVideo(name) {
        return VIDEO_EXTS.indexOf(name.split('.').pop().toLowerCase()) !== -1;
    }

    // Polls a room's status. onState gets the status payload; onGone runs if
    // the room no longer exists (cancelled) or access was lost. discard() on
    // the returned object drops the answer to a poll already on its way.
    function poll(statusUrl, onState, onGone, ms) {
        var busy = false;
        var round = 0;
        async function tick() {
            if (busy || document.hidden) return;
            busy = true;
            var mine = round;
            try {
                var response = await site.fetch(statusUrl);
                var state = await response.json();
                if (mine === round) onState(state);
            } catch (error) {
                if (error.status === 404 || error.status === 403) onGone();
            } finally {
                busy = false;
            }
        }
        tick();
        setInterval(tick, ms || POLL_MS);
        document.addEventListener('visibilitychange', function () { if (!document.hidden) tick(); });

        return { discard: function () { round++; } };
    }

    // The host's room code card (views/_room_code.php): show the full join
    // link rather than just the path, and draw its QR code.
    function initCodeCard() {
        var link = document.getElementById('joinLink');
        var fullUrl = window.location.origin + link.getAttribute('href');
        link.textContent = fullUrl;

        var qrBox = document.getElementById('joinQr');
        try {
            window.QR.render(qrBox, fullUrl);
        } catch (error) {
            qrBox.hidden = true;   // the link and code still work without it
        }
    }

    window.TierRoom = { isVideo: isVideo, poll: poll, initCodeCard: initCodeCard };
})();
