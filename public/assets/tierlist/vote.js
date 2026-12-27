// Tier List Maker: group vote. One script for both pages:
//   data-mode="host"  the list owner's room (code, live progress, finish/cancel)
//   data-mode="room"  a voter's page (one item at a time, S to D or skip)
(function () {
    'use strict';

    var root = document.getElementById('tierVote');

    // ---------------------------------------------------------------------
    // Host
    // ---------------------------------------------------------------------

    function initHost() {
        var api = root.dataset.apiBase;   // /tierlist/api/lists/3/vote
        var errorEl = document.getElementById('hostError');
        var finishBtn = document.getElementById('finishBtn');
        var voterList = document.getElementById('voterList');
        var coverage = document.getElementById('voteCoverage');
        var latest = null;
        var leaving = false;   // this tab ended the vote and is already on its way out

        TierRoom.initCodeCard();

        function fail(message) {
            leaving = false;
            errorEl.textContent = message;
            errorEl.hidden = false;
        }

        function renderVoters(state) {
            voterList.innerHTML = '';
            if (!state.voters.length) {
                var empty = document.createElement('li');
                empty.className = 'muted';
                empty.textContent = 'Nobody has joined yet.';
                voterList.appendChild(empty);
                return;
            }
            state.voters.forEach(function (v) {
                var li = document.createElement('li');
                var name = document.createElement('span');
                name.className = 'vote-voter-name';
                name.textContent = v.name;
                var count = document.createElement('span');
                var done = v.answered >= state.total;
                count.className = done ? 'is-done' : 'muted';
                count.textContent = done ? '✓ done' : v.answered + ' of ' + state.total;
                var bar = document.createElement('progress');
                bar.max = state.total;
                bar.value = v.answered;
                bar.setAttribute('aria-hidden', 'true');
                li.appendChild(name);
                li.appendChild(count);
                li.appendChild(bar);
                voterList.appendChild(li);
            });
        }

        finishBtn.addEventListener('click', async function () {
            errorEl.hidden = true;
            var notes = [];
            var voting = latest.voters.filter(function (v) { return v.answered < latest.total; }).length;
            var without = latest.total - latest.voted;
            if (voting) notes.push(voting + (voting === 1 ? ' person is' : ' people are') + ' still voting.');
            if (without) notes.push(without + (without === 1 ? ' item has' : ' items have') + ' no votes and will stay where ' + (without === 1 ? 'it is.' : 'they are.'));
            if (!confirm(['Finish the vote and move the items to the tiers the group chose?'].concat(notes).join('\n\n'))) return;
            leaving = true;
            try {
                window.location.href = (await site.postJson(api + '/finish')).url;
            } catch (error) {
                fail(error.message);
            }
        });

        document.getElementById('cancelBtn').addEventListener('click', async function () {
            errorEl.hidden = true;
            if (!confirm('Cancel the vote? Every vote so far will be discarded.')) return;
            leaving = true;
            try {
                await site.postJson(api + '/cancel');
                window.location.href = root.dataset.listUrl;
            } catch (error) {
                fail(error.message);
            }
        });

        TierRoom.poll(root.dataset.statusUrl, function (state) {
            if (leaving) return;
            if (state.status === 'closed') {   // finished from another tab
                window.location.href = root.dataset.roomUrl;
                return;
            }
            latest = state;
            finishBtn.disabled = state.voted === 0;
            coverage.textContent = state.voted === state.total
                ? 'Every item has at least one vote.'
                : state.voted + ' of ' + state.total + ' have at least one vote.';
            renderVoters(state);
        }, function () { if (!leaving) window.location.href = root.dataset.listUrl; });
    }

    // ---------------------------------------------------------------------
    // Voter
    // ---------------------------------------------------------------------

    function initRoom() {
        var base = root.dataset.roomBase;
        var items = JSON.parse(root.dataset.items);   // [{name, answered, tier}]
        var stage = document.getElementById('voteStage');
        var mediaBox = document.getElementById('voteMedia');
        var question = document.getElementById('voteQuestion');
        var donePanel = document.getElementById('voteDone');
        var errorEl = document.getElementById('voteError');
        var strip = document.getElementById('voteStrip');
        var backBtn = document.getElementById('backBtn');
        var skipBtn = document.getElementById('skipBtn');
        var tierBtns = Array.prototype.slice.call(root.querySelectorAll('.vote-tiers .tier-btn'));
        var current = -1;    // index on show, or items.length on the "all done" panel
        var ended = false;

        function answeredCount() {
            return items.filter(function (item) { return item.answered; }).length;
        }

        // The next unanswered item after `from`, wrapping round; items.length when there is none
        function nextOpen(from) {
            for (var i = 1; i <= items.length; i++) {
                var k = (from + i) % items.length;
                if (!items[k].answered) return k;
            }
            return items.length;
        }

        // ---- Sending ----
        // The page moves on at once and votes are sent in order behind it, so
        // a slow connection never holds anyone up. Only the newest answer for
        // an item is kept. A failed send is retried until it gets through.
        var queue = [];
        var sending = false;

        function send(index) {
            queue = queue.filter(function (i) { return i !== index; });
            queue.push(index);
            flush();
        }

        async function flush() {
            if (sending || ended) return;
            sending = true;
            while (queue.length && !ended) {
                var index = queue.shift();
                try {
                    await site.postJson(root.dataset.voteUrl, { file: items[index].name, tier: items[index].tier });
                    errorEl.hidden = true;
                } catch (error) {
                    if (error.status === 409 || error.status === 404) break;   // finished or cancelled: the next poll shows which
                    if (queue.indexOf(index) === -1) queue.unshift(index);
                    errorEl.textContent = 'Your last vote hasn’t been saved yet. Trying again…';
                    errorEl.hidden = false;
                    await new Promise(function (resolve) { setTimeout(resolve, 3000); });
                }
            }
            sending = false;
        }

        window.addEventListener('beforeunload', function (event) {
            if ((sending || queue.length) && !ended) event.preventDefault();
        });

        // ---- Item on show ----

        function buildMedia(item, index) {
            var src = base + '/files/' + item.name;
            var el;
            if (TierRoom.isVideo(item.name)) {
                el = document.createElement('video');
                el.src = src;
                el.muted = true;
                el.loop = true;
                el.autoplay = true;
                el.playsInline = true;
            } else {
                el = document.createElement('img');
                el.src = src;
                el.alt = 'Item ' + (index + 1);
            }
            el.className = 'showdown-media';
            el.tabIndex = 0;                 // click or Enter expands it (see lightbox.js)
            el.title = 'Click to expand';
            return el;
        }

        function preload(index) {
            if (index < items.length && !TierRoom.isVideo(items[index].name)) {
                new Image().src = base + '/files/' + items[index].name;
            }
        }

        function show(index) {
            current = index;
            var done = index >= items.length;
            stage.hidden = done;
            donePanel.hidden = !done;
            mediaBox.innerHTML = '';
            if (!done) {
                var item = items[index];
                mediaBox.appendChild(buildMedia(item, index));
                question.textContent = !item.answered ? 'Where does this one go?'
                    : item.tier ? 'You voted ' + item.tier + '. Pick another tier to change it.'
                    : 'You skipped this one.';
                tierBtns.forEach(function (btn) {
                    btn.setAttribute('aria-pressed', String(item.answered && btn.dataset.tier === item.tier));
                });
                backBtn.disabled = index === 0;
                skipBtn.textContent = item.answered ? 'Next' : 'Skip';
                preload(nextOpen(index));
            }
            render();
        }

        function answer(tier) {
            var item = items[current];
            if (!item || ended) return;
            var changed = !item.answered || item.tier !== tier;
            item.answered = true;
            item.tier = tier;
            if (changed) send(current);
            advance();
        }

        function advance() {
            show(nextOpen(current));
            if (current >= items.length) document.getElementById('voteDoneTitle').focus({ preventScroll: true });
        }

        // ---- Strip: every item with this voter's answer; tap one to go to it ----

        var cells = items.map(function (item, i) {
            var cell = document.createElement('button');
            cell.type = 'button';
            cell.className = 'vote-cell';
            var img = document.createElement('img');
            img.alt = '';
            img.loading = 'lazy';
            img.addEventListener('error', function () { img.remove(); });   // a video with no thumbnail
            img.src = base + '/thumbs/' + item.name;
            var badge = document.createElement('span');
            cell.appendChild(img);
            cell.appendChild(badge);
            cell.addEventListener('click', function () {
                show(i);
                stage.scrollIntoView({ block: 'nearest' });
            });
            strip.appendChild(cell);
            return { el: cell, badge: badge };
        });

        function render() {
            var count = answeredCount();
            document.getElementById('voteProgress').value = count;
            document.getElementById('voteCount').textContent = count + ' of ' + items.length;
            cells.forEach(function (cell, i) {
                var item = items[i];
                cell.el.classList.toggle('is-current', i === current);
                cell.badge.className = 'vote-badge' + (item.tier ? ' tier-' + item.tier.toLowerCase() : '');
                cell.badge.textContent = item.tier || (item.answered ? '–' : '');
                cell.badge.hidden = !item.answered;
                cell.el.setAttribute('aria-label', 'Item ' + (i + 1) + ': ' +
                    (item.tier ? 'you voted ' + item.tier : item.answered ? 'skipped' : 'not voted yet'));
            });
            // Scroll only the strip, never the page
            if (cells[current]) {
                var el = cells[current].el;
                strip.scrollLeft = el.offsetLeft - (strip.clientWidth - el.offsetWidth) / 2;
            }
        }

        // ---- Wiring ----

        tierBtns.forEach(function (btn) {
            btn.addEventListener('click', function () { answer(btn.dataset.tier); });
        });
        function skip() {
            if (items[current].answered) advance(); else answer(null);
        }
        skipBtn.addEventListener('click', skip);
        backBtn.addEventListener('click', function () { if (current > 0) show(current - 1); });

        document.addEventListener('keydown', function (event) {
            if (stage.hidden || event.repeat || event.ctrlKey || event.metaKey || event.altKey) return;
            if (document.body.classList.contains('lightbox-open') || document.querySelector('.dialog-overlay:not([hidden])')) return;
            if (/^(INPUT|TEXTAREA|SELECT)$/.test(event.target.tagName)) return;
            var tier = event.key.toUpperCase();
            if (tierBtns.some(function (btn) { return btn.dataset.tier === tier; })) answer(tier);
            else if (event.key === 'ArrowLeft') { if (current > 0) show(current - 1); }
            else if (event.key === 'ArrowRight') skip();
        });

        TierRoom.poll(root.dataset.statusUrl, function (state) {
            if (state.status !== 'closed' || ended) return;
            ended = true;
            window.location.reload();   // the same address now shows the results
        }, function () {
            ended = true;
            [stage, donePanel, errorEl, document.getElementById('voteStripSection')].forEach(function (el) { el.hidden = true; });
            document.getElementById('voteGone').hidden = false;
        });

        show(nextOpen(-1));
    }

    if (root.dataset.mode === 'host') initHost(); else initRoom();
})();
