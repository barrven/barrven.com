// A course draft's page (decisions.md D29): asks for the outline, runs the outline editor, then has the
// lessons written one at a time. The server finishes a lesson even if this page goes away, so after a
// lost connection or a reload the page reads the state and carries on from there.
(function () {
    'use strict';

    var page = document.getElementById('quiz-draft');
    var base = page.dataset.base;
    var step = page.dataset.step;
    var status = page.querySelector('[data-status]');
    var bar = page.querySelector('[data-progress]');
    var retry = page.querySelector('[data-retry]');
    var POLL_MS = 4000;
    var MAX_LOST = 30;   // polls in a row without an answer before giving up

    function wait(ms) {
        return new Promise(function (resolve) { setTimeout(resolve, ms); });
    }

    // The draft's state, or null when the connection dropped or the server gave no usable answer.
    async function ask(path, post) {
        try {
            var response = await site.fetch(base + path, post ? { method: 'POST' } : {});
            return await response.json();
        } catch (e) {
            // site.fetch throws the server's message with its status; no status means the connection dropped.
            if (e.status === 401 || e.status === 403 || e.status === 404) { throw e; }
            return null;
        }
    }

    function busy(text) {
        status.textContent = text;
        status.classList.remove('error-msg');
        if (bar) { bar.hidden = false; }
        if (retry) { retry.hidden = true; }
    }

    function stopped(text) {
        status.textContent = text;
        status.classList.add('error-msg');
        if (bar) { bar.hidden = true; }
        if (retry) { retry.hidden = false; }
    }

    // Run `next(state)` until it says it is finished. It returns the path to POST, 'poll' to wait, or null to stop.
    async function drive(next) {
        var lost = 0;
        try {
            var state = await ask('/state', false);
            for (;;) {
                if (state === null) {
                    if (++lost > MAX_LOST) { throw new Error('The connection was lost. What is written so far is kept.'); }
                    await wait(POLL_MS);
                    state = await ask('/state', false);
                    continue;
                }
                lost = 0;
                var path = next(state);
                if (path === null) { return; }
                if (path === 'poll') {
                    await wait(POLL_MS);
                    state = await ask('/state', false);
                } else {
                    state = await ask(path, true);
                }
            }
        } catch (e) {
            stopped(e.message);
        }
    }

    // ---- the outline ----

    function plan(again) {
        busy('Planning the course. This usually takes under a minute.');
        drive(function (state) {
            if (state.outline === 'ready') { location.reload(); return null; }
            if (state.outline === 'busy') { return 'poll'; }
            if (state.outline === 'failed' && !again) { stopped(state.error); return null; }
            again = false;
            return '/outline';
        });
    }

    // ---- the lessons ----

    function showLessons(lessons) {
        var labels = { waiting: 'Waiting', busy: 'Writing…', done: '✓ Written', failed: 'Not written' };
        lessons.forEach(function (lesson) {
            var label = page.querySelector('[data-lesson="' + lesson.n + '"] [data-lesson-status]');
            label.textContent = labels[lesson.status];
            label.className = lesson.status === 'done' ? 'quiz-read-mark' : 'muted';
        });
    }

    function write(again) {
        busy('Writing the lessons.');
        drive(function (state) {
            var done = state.lessons.filter(function (l) { return l.status === 'done'; }).length;
            showLessons(state.lessons);
            if (done === state.lessons.length) { location.reload(); return null; }
            busy(done + ' of ' + state.lessons.length + ' lessons written. You can leave this page and come back: it carries on when you open it again.');
            if (state.lessons.some(function (l) { return l.status === 'busy'; })) { return 'poll'; }
            var failed = state.lessons.find(function (l) { return l.status === 'failed'; });
            if (failed && !again) { stopped('Lesson ' + failed.n + ': ' + failed.error); return null; }
            again = false;
            var next = failed || state.lessons.find(function (l) { return l.status === 'waiting'; });
            showLessons([{ n: next.n, status: 'busy' }]);
            return '/lessons/' + next.n;
        });
    }

    function rewrite(button) {
        var n = Number(button.dataset.rewrite);
        var sent = false;
        page.querySelectorAll('[data-rewrite]').forEach(function (b) { b.disabled = true; });
        busy('Writing lesson ' + n + ' again.');
        drive(function (state) {
            var lesson = state.lessons.find(function (l) { return l.n === n; });
            if (state.lessons.some(function (l) { return l.status === 'busy'; })) { return 'poll'; }
            if (!sent) { sent = true; return '/lessons/' + n + '?rewrite=1'; }
            if (lesson.status === 'failed') {
                stopped('Lesson ' + n + ' was not changed: ' + lesson.error);
                page.querySelectorAll('[data-rewrite]').forEach(function (b) { b.disabled = false; });
                return null;
            }
            location.hash = 'lesson-' + n;
            location.reload();
            return null;
        });
    }

    // ---- the outline editor ----

    function editor(form) {
        var rows = form.querySelector('[data-rows]');
        var count = form.querySelector('[data-count]');
        var max = Number(rows.dataset.max);

        function update() {
            var n = rows.querySelectorAll('[data-row="lesson"]').length;
            count.textContent = n + (n === 1 ? ' lesson' : ' lessons') + ' (at most ' + max + ').';
            form.querySelector('[data-add="lesson"]').disabled = n >= max;
        }

        form.querySelectorAll('[data-row-buttons]').forEach(function (el) { el.hidden = false; });
        form.addEventListener('click', function (event) {
            var button = event.target.closest('button[type="button"]');
            if (!button) { return; }
            var row = button.closest('[data-row]');
            if (button.dataset.add) {
                var copy = form.querySelector('[data-template="' + button.dataset.add + '"]').content.firstElementChild.cloneNode(true);
                copy.querySelector('[data-row-buttons]').hidden = false;
                rows.appendChild(copy);
                copy.querySelector('input[type="text"]').focus();
            } else if (button.dataset.move === 'up' && row.previousElementSibling) {
                rows.insertBefore(row, row.previousElementSibling);
                button.focus();
            } else if (button.dataset.move === 'down' && row.nextElementSibling) {
                rows.insertBefore(row.nextElementSibling, row);
                button.focus();
            } else if ('remove' in button.dataset) {
                row.remove();
            }
            update();
        });
        update();
    }

    if (step === 'outline') { plan(false); }
    if (step === 'write') { write(false); }
    if (step === 'plan') { editor(page.querySelector('[data-outline]')); }
    if (retry) { retry.addEventListener('click', function () { step === 'outline' ? plan(true) : write(true); }); }
    page.querySelectorAll('[data-rewrite]').forEach(function (button) {
        button.addEventListener('click', function () { rewrite(button); });
    });
    if (step === 'review' && /^#lesson-\d+$/.test(location.hash)) {
        var opened = page.querySelector(location.hash + ' details');
        if (opened) { opened.open = true; }
    }
})();
