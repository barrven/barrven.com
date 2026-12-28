// Tier List Maker: group vote. The whole room votes on the same item at the
// same time; the server decides which one, and both pages just show its state:
//   data-mode="host"  the list owner's page (who's here, previous/next, reopen, finish)
//   data-mode="room"  a voter's page
// The host page has the tier buttons too once the owner has joined as a voter.
(function () {
    'use strict';

    var POLL_MS = 1500;     // TierVoteStore::PRESENT_SECONDS assumes this
    var SETTLE_MS = 500;    // a new item ignores votes for this long, so a tap meant for the last one doesn't land on it

    var root = document.getElementById('tierVote');
    var isHost = root.dataset.mode === 'host';
    var base = root.dataset.roomBase;
    var items = JSON.parse(root.dataset.items);
    var stage = document.getElementById('voteStage');
    var mediaBox = document.getElementById('voteMedia');
    var question = document.getElementById('voteQuestion');
    var tally = document.getElementById('voteTally');
    var tiersBox = document.getElementById('voteTiers');   // missing on the host page until the owner joins
    var errorEl = document.getElementById('voteError');
    var tierBtns = tiersBox ? Array.prototype.slice.call(tiersBox.querySelectorAll('.tier-btn')) : [];
    var skipBtn = document.getElementById('skipBtn');

    var state = null;
    var shownName = null;
    var shownAt = 0;
    var busy = false;       // a vote or a host action is on its way
    var leaving = false;

    function people(n) { return n + (n === 1 ? ' person' : ' people'); }

    function fail(message) {
        errorEl.textContent = message;
        errorEl.hidden = false;
    }

    // ---------------------------------------------------------------------
    // Talking to the server
    // ---------------------------------------------------------------------

    // Votes and host actions answer with the new state, so the page doesn't
    // wait for the next poll. A poll already on its way then holds older news.
    async function post(url, body) {
        if (busy || leaving) return;
        busy = true;
        errorEl.hidden = true;
        poller.discard();
        try {
            var next = await site.postJson(url, body);
            poller.discard();
            apply(next);
        } catch (error) {
            // 409: the item locked first. The next poll shows where the room is now.
            fail(error.status === 409 ? error.message : 'That didn’t go through. ' + error.message);
        } finally {
            busy = false;
            if (state) render();
        }
    }

    function vote(tier) {
        if (!tiersBox || !state || !state.started || state.item.locked || Date.now() - shownAt < SETTLE_MS) return;
        post(root.dataset.voteUrl, { file: state.item.name, tier: tier });
    }

    // ---------------------------------------------------------------------
    // The item on show (both pages)
    // ---------------------------------------------------------------------

    function buildMedia(name) {
        var el;
        if (TierRoom.isVideo(name)) {
            el = document.createElement('video');
            el.muted = true;
            el.loop = true;
            el.autoplay = true;
            el.playsInline = true;
        } else {
            el = document.createElement('img');
            el.alt = 'Item ' + state.item.position;
        }
        el.src = base + '/files/' + name;
        el.className = 'showdown-media';
        el.tabIndex = 0;                 // click or Enter expands it (see lightbox.js)
        el.title = 'Click to expand';
        return el;
    }

    function preload(name) {
        if (name && !TierRoom.isVideo(name)) new Image().src = base + '/files/' + name;
    }

    function questionText() {
        var item = state.item;
        if (item.locked) {
            var result = item.tier ? 'Votes are locked: ' + item.tier + ' tier.' : 'Locked with no votes.';
            var allLocked = state.outcomes.indexOf(null) === -1;
            if (allLocked) return result + (isHost ? ' That was the last one. Finish when you’re ready.' : ' That was the last one. Waiting for the host to finish.');
            return result + (isHost ? ' Reopen them to vote again.' : ' Waiting for the host.');
        }
        if (state.mine && state.mine.voted) {
            return (state.mine.tier ? 'You voted ' + state.mine.tier + '.' : 'You skipped this one.') +
                (state.waiting ? ' Waiting for ' + people(state.waiting) + '.' : '');
        }
        return state.mine ? 'Where does this one go?' : 'The room is voting on this one.';
    }

    function renderStage() {
        var item = state.item;
        stage.hidden = !state.started;
        if (!state.started) return;

        if (item.name !== shownName) {
            // A blown-up picture of the last item would hide the new one
            if (document.body.classList.contains('lightbox-open')) document.querySelector('.lightbox .viewer-close').click();
            shownName = item.name;
            shownAt = Date.now();
            errorEl.hidden = true;
            mediaBox.innerHTML = '';
            mediaBox.appendChild(buildMedia(item.name));
            preload(items[item.position]);   // positions count from 1, so this is the next one
        }

        var bar = document.getElementById('voteProgress');
        bar.max = items.length;
        bar.value = state.outcomes.filter(function (o) { return o !== null; }).length;
        document.getElementById('voteCount').textContent = item.position + ' of ' + items.length;
        setText(question, questionText());

        tally.hidden = !item.locked || !item.tier;
        tally.innerHTML = '';
        if (!tally.hidden) {
            Object.keys(item.votes).forEach(function (tier) {
                var chip = document.createElement('span');
                chip.className = 'vote-chip tier-' + tier.toLowerCase();
                chip.textContent = tier + ' ' + item.votes[tier];
                tally.appendChild(chip);
            });
        }

        if (tiersBox) {
            var mine = state.mine;
            tierBtns.forEach(function (btn) {
                btn.disabled = item.locked;
                btn.setAttribute('aria-pressed', String(!!mine && mine.voted && mine.tier === btn.dataset.tier));
            });
            skipBtn.disabled = item.locked;
            skipBtn.setAttribute('aria-pressed', String(!!mine && mine.voted && mine.tier === null));
        }
    }

    // Live regions are read out when written to, so only write what changed
    function setText(el, text) {
        if (el.textContent !== text) el.textContent = text;
    }

    tierBtns.forEach(function (btn) {
        btn.addEventListener('click', function () { vote(btn.dataset.tier); });
    });
    if (skipBtn) skipBtn.addEventListener('click', function () { vote(null); });

    document.addEventListener('keydown', function (event) {
        if (stage.hidden || event.repeat || event.ctrlKey || event.metaKey || event.altKey) return;
        if (document.body.classList.contains('lightbox-open') || document.querySelector('.dialog-overlay:not([hidden])')) return;
        if (/^(INPUT|TEXTAREA|SELECT)$/.test(event.target.tagName)) return;
        var tier = event.key.toUpperCase();
        if (tierBtns.some(function (btn) { return btn.dataset.tier === tier; })) vote(tier);
        else if (isHost && event.key === 'ArrowLeft') host.go(-1);
        else if (isHost && event.key === 'ArrowRight') host.go(1);
    });

    // ---------------------------------------------------------------------
    // Host
    // ---------------------------------------------------------------------

    function createHost() {
        var api = root.dataset.apiBase;   // /tierlist/api/lists/3/vote
        var startBtn = document.getElementById('startBtn');
        var finishBtn = document.getElementById('finishBtn');
        var prevBtn = document.getElementById('prevItemBtn');
        var nextBtn = document.getElementById('nextItemBtn');
        var lockBtn = document.getElementById('lockBtn');
        var reopenBtn = document.getElementById('reopenBtn');
        var strip = document.getElementById('voteStrip');
        var voterList = document.getElementById('voterList');
        var waiting = document.getElementById('voteWaiting');
        var stripAt = 0;

        TierRoom.initCodeCard();

        function control(action, position) {
            post(api + '/control', { action: action, position: position });
        }

        function go(delta) {
            var to = state.item.position + delta;
            if (to >= 1 && to <= items.length) control('goto', to);
        }

        var cells = items.map(function (name, i) {
            var cell = document.createElement('button');
            cell.type = 'button';
            cell.className = 'vote-cell';
            var img = document.createElement('img');
            img.alt = '';
            img.loading = 'lazy';
            img.addEventListener('error', function () { img.remove(); });   // a video with no thumbnail
            img.src = base + '/thumbs/' + name;
            var badge = document.createElement('span');
            cell.appendChild(img);
            cell.appendChild(badge);
            cell.addEventListener('click', function () { control('goto', i + 1); });
            strip.appendChild(cell);
            return { el: cell, badge: badge };
        });

        function renderStrip() {
            cells.forEach(function (cell, i) {
                var outcome = state.outcomes[i];
                cell.el.classList.toggle('is-current', i + 1 === state.item.position);
                cell.badge.hidden = outcome === null;
                cell.badge.className = 'vote-badge' + (outcome ? ' tier-' + outcome.toLowerCase() : '');
                cell.badge.textContent = outcome || '–';
                cell.el.setAttribute('aria-label', 'Show item ' + (i + 1) + ': ' +
                    (outcome ? outcome + ' tier' : outcome === '' ? 'locked with no votes' : 'open'));
            });
            if (stripAt !== state.item.position && !stage.hidden) {   // scroll only the strip, never the page
                stripAt = state.item.position;
                var el = cells[stripAt - 1].el;
                strip.scrollLeft = el.offsetLeft - (strip.clientWidth - el.offsetWidth) / 2;
            }
        }

        function renderVoters() {
            var here = state.voters.filter(function (v) { return v.present; });
            var voting = state.started && !state.item.locked;
            setText(waiting, !here.length ? ''
                : !voting ? people(here.length) + ' here.'
                : state.waiting + ' of ' + here.length + ' left to vote.');

            voterList.innerHTML = '';
            if (!state.voters.length) {
                var empty = document.createElement('li');
                empty.className = 'muted';
                empty.textContent = 'Nobody has joined yet.';
                voterList.appendChild(empty);
            }
            here.concat(state.voters.filter(function (v) { return !v.present; })).forEach(function (v) {
                var li = document.createElement('li');
                var name = document.createElement('span');
                name.className = 'vote-voter-name';
                name.textContent = v.name;
                var note = document.createElement('span');
                note.className = v.present && state.started && v.voted ? 'is-done' : 'muted';
                note.textContent = !v.present ? 'left' : !state.started ? 'ready' : v.voted ? '✓ voted' : voting ? 'voting…' : 'didn’t vote';
                li.classList.toggle('is-away', !v.present);
                li.appendChild(name);
                li.appendChild(note);
                voterList.appendChild(li);
            });
        }

        function renderHost() {
            var locked = state.item.locked;
            var here = state.voters.filter(function (v) { return v.present; }).length;
            document.getElementById('voteGrid').classList.toggle('is-live', state.started);
            startBtn.hidden = state.started;
            startBtn.disabled = busy || !state.voters.length;
            startBtn.textContent = here ? 'Start voting (' + here + ' here)' : 'Start voting';
            finishBtn.hidden = !state.started;
            finishBtn.disabled = busy || !state.has_votes;
            prevBtn.disabled = busy || state.item.position === 1;
            nextBtn.disabled = busy || state.item.position === items.length;
            lockBtn.hidden = locked;
            lockBtn.disabled = busy;
            reopenBtn.hidden = !locked;
            reopenBtn.disabled = busy;
            renderStrip();
            renderVoters();
        }

        startBtn.addEventListener('click', function () { control('start'); });
        prevBtn.addEventListener('click', function () { go(-1); });
        nextBtn.addEventListener('click', function () { go(1); });
        lockBtn.addEventListener('click', function () { control('lock', state.item.position); });
        reopenBtn.addEventListener('click', function () { control('reopen', state.item.position); });

        async function leave(message, path, url) {
            errorEl.hidden = true;
            if (!confirm(message)) return;
            leaving = true;
            try {
                var result = await site.postJson(api + path);
                window.location.href = result.url || url;
            } catch (error) {
                leaving = false;
                fail(error.message);
            }
        }

        finishBtn.addEventListener('click', function () {
            var open = state.outcomes.filter(function (o) { return o === null; }).length;
            leave('Finish the vote and move the items to the tiers the group chose?' +
                (open ? '\n\n' + open + (open === 1 ? ' item is' : ' items are') + ' still open. Items with no votes stay where they are.' : ''), '/finish');
        });
        document.getElementById('cancelBtn').addEventListener('click', function () {
            leave('Cancel the vote? Every vote so far will be discarded.', '/cancel', root.dataset.listUrl);
        });

        return { render: renderHost, go: go };
    }

    // ---------------------------------------------------------------------
    // Both
    // ---------------------------------------------------------------------

    function render() {
        renderStage();
        if (isHost) {
            host.render();
        } else {
            document.getElementById('voteLobby').hidden = state.started;
            var here = state.voters.filter(function (v) { return v.present; }).length;
            setText(document.getElementById('voteLobbyCount'), people(here) + ' here so far.');
        }
    }

    function apply(next) {
        if (leaving) return;
        if (next.status === 'closed') {   // the room's address now shows the results
            leaving = true;
            window.location.href = base;
            return;
        }
        state = next;
        render();
    }

    var host = isHost ? createHost() : null;
    var poller = TierRoom.poll(root.dataset.statusUrl, apply, function () {
        if (leaving) return;
        leaving = true;
        if (isHost) {
            window.location.href = root.dataset.listUrl;
            return;
        }
        [stage, errorEl, document.getElementById('voteLobby')].forEach(function (el) { el.hidden = true; });
        document.getElementById('voteGone').hidden = false;
    }, POLL_MS);
})();
