// Tier List Maker: Final Showdown. One script for both pages:
//   data-mode="host"  the list owner's room (code, live voters, end/cancel)
//   data-mode="room"  a voter's page (rank the items, submit, wait, results)
(function () {
    'use strict';

    var root = document.getElementById('showdown');
    var mode = root.dataset.mode;
    var VIDEO_EXTS = ['mp4', 'webm', 'ogv', 'ogg', 'mov'];
    var POLL_MS = 2500;

    var voterList = document.getElementById('voterList');

    function renderVoters(voters) {
        if (!voterList) return;
        voterList.innerHTML = '';
        if (!voters.length) {
            var empty = document.createElement('li');
            empty.className = 'muted';
            empty.textContent = 'Nobody has joined yet.';
            voterList.appendChild(empty);
            return;
        }
        voters.forEach(function (v) {
            var li = document.createElement('li');
            li.className = v.submitted ? 'is-done' : 'is-pending';
            li.textContent = v.name + (v.submitted ? ' ✓ submitted' : ' … ranking');
            voterList.appendChild(li);
        });
    }

    // Polls the room's status. onState gets the status payload; onGone runs if
    // the showdown no longer exists (cancelled) or access was lost.
    function poll(onState, onGone) {
        var busy = false;
        async function tick() {
            if (busy || document.hidden) return;
            busy = true;
            try {
                var response = await site.fetch(root.dataset.statusUrl);
                onState(await response.json());
            } catch (error) {
                if (error.status === 404 || error.status === 403) onGone();
            } finally {
                busy = false;
            }
        }
        tick();
        setInterval(tick, POLL_MS);
        document.addEventListener('visibilitychange', function () { if (!document.hidden) tick(); });
    }

    // ---------------------------------------------------------------------
    // Host
    // ---------------------------------------------------------------------

    function initHost() {
        var api = root.dataset.apiBase;                         // /tierlist/api/lists/3
        var listUrl = api.replace('/api/lists/', '/lists/');    // /tierlist/lists/3
        var errorEl = document.getElementById('hostError');

        // Show the full join link rather than just the path
        var link = document.getElementById('joinLink');
        link.textContent = window.location.origin + link.getAttribute('href');

        function fail(message) {
            errorEl.textContent = message;
            errorEl.hidden = false;
        }

        document.getElementById('endNowBtn').addEventListener('click', async function () {
            errorEl.hidden = true;
            if (!confirm('End the showdown now? Only rankings already submitted will count.')) return;
            try {
                await site.postJson(api + '/showdown/end');
                window.location.href = listUrl;
            } catch (error) {
                fail(error.message);
            }
        });

        document.getElementById('cancelBtn').addEventListener('click', async function () {
            errorEl.hidden = true;
            if (!confirm('Cancel the showdown? All submitted rankings will be discarded.')) return;
            try {
                await site.postJson(api + '/showdown/cancel');
                window.location.href = listUrl;
            } catch (error) {
                fail(error.message);
            }
        });

        poll(function (state) {
            if (state.status === 'closed') {
                window.location.href = state.list_url;
                return;
            }
            renderVoters(state.voters);
        }, function () { window.location.href = listUrl; });
    }

    // ---------------------------------------------------------------------
    // Voter room
    // ---------------------------------------------------------------------

    function shuffle(array) {
        for (var i = array.length - 1; i > 0; i--) {
            var j = Math.floor(Math.random() * (i + 1));
            var tmp = array[i]; array[i] = array[j]; array[j] = tmp;
        }
        return array;
    }

    function mediaElement(name) {
        var src = root.dataset.fileBase + '/' + name;
        var ext = name.split('.').pop().toLowerCase();
        var el;
        if (VIDEO_EXTS.indexOf(ext) !== -1) {
            el = document.createElement('video');
            el.src = src;
            el.muted = true;
            el.loop = true;
            el.playsInline = true;
            el.preload = 'metadata';
            el.controls = true;
        } else {
            el = document.createElement('img');
            el.src = src;
            el.alt = '';
        }
        el.className = 'showdown-media';
        return el;
    }

    function initRoom() {
        var state = root.dataset.state;

        function reload() { window.location.reload(); }

        if (state === 'closed') return;

        var votePanel = document.getElementById('votePanel');
        var waitPanel = document.getElementById('waitPanel');

        if (state === 'voting') {
            var rankList = document.getElementById('rankList');
            var errorEl = document.getElementById('voteError');
            var submitBtn = document.getElementById('submitRankBtn');
            var order = shuffle(JSON.parse(rankList.dataset.items));

            var render = function () {
                rankList.innerHTML = '';
                order.forEach(function (name, i) {
                    var li = document.createElement('li');
                    li.className = 'showdown-rank-item';

                    var num = document.createElement('span');
                    num.className = 'showdown-rank-num';
                    num.textContent = String(i + 1);

                    var buttons = document.createElement('span');
                    buttons.className = 'showdown-rank-btns';
                    [['▲', -1, 'Move up'], ['▼', 1, 'Move down']].forEach(function (def) {
                        var b = document.createElement('button');
                        b.type = 'button';
                        b.className = 'btn btn-secondary btn-sm';
                        b.textContent = def[0];
                        b.setAttribute('aria-label', def[2]);
                        b.disabled = i + def[1] < 0 || i + def[1] >= order.length;
                        b.addEventListener('click', function () {
                            var other = order[i + def[1]];
                            order[i + def[1]] = name;
                            order[i] = other;
                            render();
                        });
                        buttons.appendChild(b);
                    });

                    li.appendChild(num);
                    li.appendChild(mediaElement(name));
                    li.appendChild(buttons);
                    rankList.appendChild(li);
                });
            };
            render();

            submitBtn.addEventListener('click', async function () {
                errorEl.hidden = true;
                if (!confirm('Submit this ranking? You can’t change it afterwards.')) return;
                submitBtn.disabled = true;
                try {
                    var result = await site.postJson(root.dataset.rankUrl, { order: order });
                    if (result.closed) { reload(); return; }
                    votePanel.hidden = true;
                    waitPanel.hidden = false;
                    startWaiting();
                } catch (error) {
                    errorEl.textContent = error.message;
                    errorEl.hidden = false;
                    submitBtn.disabled = false;
                }
            });
        }

        function startWaiting() {
            poll(function (s) {
                if (s.status === 'closed') { reload(); return; }
                renderVoters(s.voters);
            }, reload);
        }

        if (state === 'waiting') {
            startWaiting();
        } else {
            // Still ranking: if the host cancels or ends it, show what happened
            poll(function (s) { if (s.status === 'closed') reload(); }, reload);
        }
    }

    if (mode === 'host') initHost(); else initRoom();
})();
