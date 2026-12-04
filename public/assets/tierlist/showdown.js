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
        var fullUrl = window.location.origin + link.getAttribute('href');
        link.textContent = fullUrl;

        var qrBox = document.getElementById('joinQr');
        try {
            window.QR.render(qrBox, fullUrl);
        } catch (error) {
            qrBox.hidden = true;   // the link and code still work without it
        }

        function fail(message) {
            errorEl.textContent = message;
            errorEl.hidden = false;
        }

        // Lobby phase: the host locks the room and opens voting
        var startBtn = document.getElementById('startVotingBtn');
        if (startBtn) {
            startBtn.addEventListener('click', async function () {
                errorEl.hidden = true;
                if (!confirm('Start voting? Nobody else will be able to join.')) return;
                startBtn.disabled = true;
                try {
                    await site.postJson(api + '/showdown/start-voting');
                    window.location.reload();
                } catch (error) {
                    fail(error.message);
                    startBtn.disabled = false;
                }
            });
        }

        // Voting phase: the host can end early, counting only submitted rankings
        var endBtn = document.getElementById('endNowBtn');
        if (endBtn) {
            endBtn.addEventListener('click', async function () {
                errorEl.hidden = true;
                if (!confirm('End the showdown now? Only rankings already submitted will count.')) return;
                try {
                    await site.postJson(api + '/showdown/end');
                    window.location.href = listUrl;
                } catch (error) {
                    fail(error.message);
                }
            });
        }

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
            // Voting was started from another tab: show the locked view
            if (state.voting !== (root.dataset.voting === '1')) {
                window.location.reload();
                return;
            }
            if (startBtn) {
                var n = state.voters.length;
                startBtn.disabled = n === 0;
                startBtn.textContent = n ? 'Start voting (' + n + ' joined)' : 'Start voting';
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
        } else {
            el = document.createElement('img');
            el.src = src;
            el.alt = '';
        }
        el.className = 'showdown-media';
        el.tabIndex = 0;                      // click or Enter expands it (see lightbox.js)
        el.title = 'Click to expand';
        return el;
    }

    // The ranking list. Rows are created once and moved around, so moves can
    // be animated (FLIP: note where rows are, move them in the DOM, then slide
    // each from its old spot to its new one). Rows reorder three ways: the
    // up/down buttons, dragging the handle with a mouse, or with a finger/pen.
    // Pointer events cover all three, so touch needs no separate code.
    function createRanking(list, initial) {
        var order = initial.slice();
        var rows = {};   // file name -> { li, num, up, down }
        var reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
        var MOVE_MS = 260;
        var drag = null;

        function makeButton(label, text, onClick) {
            var b = document.createElement('button');
            b.type = 'button';
            b.className = 'btn btn-secondary btn-sm';
            b.textContent = text;
            b.setAttribute('aria-label', label);
            b.addEventListener('click', onClick);
            return b;
        }

        function buildRow(name) {
            var li = document.createElement('li');
            li.className = 'showdown-rank-item';

            var handle = document.createElement('span');
            handle.className = 'showdown-rank-handle';
            handle.textContent = '☰';
            handle.title = 'Drag to reorder';
            handle.setAttribute('aria-hidden', 'true');
            handle.addEventListener('pointerdown', function (event) { startDrag(name, event); });

            var num = document.createElement('span');
            num.className = 'showdown-rank-num';

            var buttons = document.createElement('span');
            buttons.className = 'showdown-rank-btns';
            var up = makeButton('Move up', '▲', function () { moveBy(name, -1); });
            var down = makeButton('Move down', '▼', function () { moveBy(name, 1); });
            buttons.appendChild(up);
            buttons.appendChild(down);

            li.appendChild(handle);
            li.appendChild(num);
            li.appendChild(mediaElement(name));
            li.appendChild(buttons);
            list.appendChild(li);

            return { li: li, num: num, up: up, down: down };
        }

        function renumber() {
            order.forEach(function (name, i) {
                var row = rows[name];
                row.num.textContent = String(i + 1);
                row.up.disabled = i === 0;
                row.down.disabled = i === order.length - 1;
            });
        }

        // Runs mutate() (which reorders the DOM) and animates every row except
        // `skip` from where it was to where it ends up.
        function flip(mutate, skip) {
            var lis = order.map(function (name) { return rows[name].li; });
            var before = lis.map(function (li) { return li.getBoundingClientRect().top; });

            lis.forEach(function (li) {
                if (li === skip) return;
                li.style.transition = 'none';
                li.style.transform = '';
            });
            mutate();
            if (reduceMotion.matches) return;

            lis.forEach(function (li, i) {
                if (li === skip) return;
                var dy = before[i] - li.getBoundingClientRect().top;
                if (dy) li.style.transform = 'translateY(' + dy + 'px)';
            });
            void list.offsetHeight;   // commit the starting positions before animating
            lis.forEach(function (li) {
                if (li === skip) return;
                li.style.transition = 'transform ' + MOVE_MS + 'ms cubic-bezier(0.2, 0.8, 0.2, 1)';
                li.style.transform = '';
            });
        }

        function highlight(li) {
            li.classList.remove('just-moved');
            void li.offsetWidth;   // restart the animation if it's already running
            li.classList.add('just-moved');
            setTimeout(function () { li.classList.remove('just-moved'); }, 900);
        }

        // Keeps a moved row on screen so the eye can follow it
        function keepInView(li) {
            var r = li.getBoundingClientRect();
            if (r.top < 0 || r.bottom > window.innerHeight) {
                li.scrollIntoView({ block: 'nearest', behavior: reduceMotion.matches ? 'auto' : 'smooth' });
            }
        }

        function moveBy(name, delta) {
            var from = order.indexOf(name);
            var to = from + delta;
            if (to < 0 || to >= order.length) return;

            var moved = rows[name].li;
            var other = rows[order[to]].li;
            flip(function () {
                order[from] = order[to];
                order[to] = name;
                if (delta < 0) list.insertBefore(moved, other); else list.insertBefore(other, moved);
            });
            renumber();
            highlight(moved);
            setTimeout(function () { keepInView(moved); }, reduceMotion.matches ? 0 : MOVE_MS);
        }

        // ---- Dragging ----
        // The dragged row follows the pointer via a transform and never moves
        // in the DOM; the rows it passes over move around it.

        function startDrag(name, event) {
            if (drag || (event.pointerType === 'mouse' && event.button !== 0)) return;
            event.preventDefault();   // no text selection, no native drag, no touch scroll

            var li = rows[name].li;
            drag = {
                name: name,
                li: li,
                pointerId: event.pointerId,
                grab: event.clientY - li.getBoundingClientRect().top,   // where inside the row it was grabbed
                y: event.clientY,
                shift: 0,   // current translateY of the row
                frame: 0
            };
            li.style.transition = 'none';
            li.classList.add('is-dragging');
            list.classList.add('is-sorting');

            window.addEventListener('pointermove', onDragMove);
            window.addEventListener('pointerup', endDrag);
            window.addEventListener('pointercancel', endDrag);
            drag.frame = requestAnimationFrame(dragFrame);
        }

        function onDragMove(event) {
            if (drag && event.pointerId === drag.pointerId) drag.y = event.clientY;
        }

        function dragFrame() {
            if (!drag) return;

            // Scroll the page when the pointer is near the top or bottom edge
            var edge = 80;
            var speed = 0;
            if (drag.y < edge) speed = -Math.ceil((edge - drag.y) / 4);
            else if (drag.y > window.innerHeight - edge) speed = Math.ceil((drag.y - (window.innerHeight - edge)) / 4);
            if (speed) window.scrollBy(0, speed);

            positionDragged();
            drag.frame = requestAnimationFrame(dragFrame);
        }

        function positionDragged() {
            var li = drag.li;
            var natural = li.getBoundingClientRect().top - drag.shift;   // where the row would sit with no transform
            drag.shift = drag.y - drag.grab - natural;
            li.style.transform = 'translateY(' + drag.shift + 'px)';

            // Its new slot = how many other rows have their middle above the dragged row's middle
            var center = drag.y - drag.grab - list.getBoundingClientRect().top + li.offsetHeight / 2;
            var from = order.indexOf(drag.name);
            var to = 0;
            order.forEach(function (name) {
                if (name === drag.name) return;
                var other = rows[name].li;
                if (other.offsetTop + other.offsetHeight / 2 < center) to++;
            });
            if (to !== from) reorderDuringDrag(from, to);
        }

        function reorderDuringDrag(from, to) {
            var li = drag.li;
            flip(function () {
                var name = order.splice(from, 1)[0];
                order.splice(to, 0, name);
                var k;
                if (to > from) {
                    for (k = from; k < to; k++) list.insertBefore(rows[order[k]].li, li);
                } else {
                    for (k = from; k > to; k--) list.insertBefore(rows[order[k]].li, li.nextSibling);
                }
            }, li);
            renumber();
        }

        function endDrag(event) {
            if (!drag || (event && event.pointerId !== drag.pointerId)) return;
            cancelAnimationFrame(drag.frame);
            window.removeEventListener('pointermove', onDragMove);
            window.removeEventListener('pointerup', endDrag);
            window.removeEventListener('pointercancel', endDrag);

            var li = drag.li;
            drag = null;
            list.classList.remove('is-sorting');

            // Glide into the slot, then drop the lifted look
            if (!reduceMotion.matches) li.style.transition = 'transform 180ms ease-out';
            li.style.transform = '';
            setTimeout(function () { li.classList.remove('is-dragging'); }, reduceMotion.matches ? 0 : 180);
            highlight(li);
        }

        order.forEach(function (name) { rows[name] = buildRow(name); });
        renumber();

        return { order: function () { return order.slice(); } };
    }

    function initRoom() {
        var state = root.dataset.state;

        function reload() { window.location.reload(); }

        if (state === 'closed') return;

        // Waiting in the lobby: show who's here, and reload into the ranking once voting starts
        if (state === 'lobby') {
            poll(function (s) {
                if (s.status === 'closed' || s.voting) { reload(); return; }
                renderVoters(s.voters);
            }, reload);
            return;
        }

        var votePanel = document.getElementById('votePanel');
        var waitPanel = document.getElementById('waitPanel');

        if (state === 'voting') {
            var rankList = document.getElementById('rankList');
            var errorEl = document.getElementById('voteError');
            var submitBtn = document.getElementById('submitRankBtn');
            var ranking = createRanking(rankList, shuffle(JSON.parse(rankList.dataset.items)));

            submitBtn.addEventListener('click', async function () {
                errorEl.hidden = true;
                if (!confirm('Submit this ranking? You can’t change it afterwards.')) return;
                submitBtn.disabled = true;
                try {
                    var result = await site.postJson(root.dataset.rankUrl, { order: ranking.order() });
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
