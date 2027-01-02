// A course's Pictures page (decisions.md D32): has pictures found for one lesson after another, and lets the
// owner replace or remove any. Changes here are saved at once. Wikimedia Commons is often too busy; the lesson
// then goes to the back of the queue and is tried again after a pause.
(function () {
    'use strict';

    var page = document.getElementById('quiz-pictures-page');
    var base = page.dataset.base;
    var data = JSON.parse(page.dataset.pictures);
    var lessons = data.lessons;
    var images = data.images;
    var holder = page.querySelector('[data-lessons]');
    var start = page.querySelector('[data-start]');
    var stop = page.querySelector('[data-stop]');
    var status = page.querySelector('[data-status]');
    var bar = page.querySelector('[data-progress]');
    var MAX_TRIES = 8;       // for one lesson while Commons is busy
    var running = false;
    var stopping = false;

    function make(tag, className, text) {
        var el = document.createElement(tag);
        if (className) { el.className = className; }
        if (text) { el.textContent = text; }
        return el;
    }

    function button(label, name, onClick) {
        var b = make('button', 'btn btn-secondary btn-sm', label);
        b.type = 'button';
        b.setAttribute('aria-label', label + ': ' + name);
        b.addEventListener('click', onClick);
        return b;
    }

    function of(slug) { return images.filter(function (i) { return i.lesson === slug; }); }
    function waiting() { return lessons.filter(function (l) { return !l.done && !of(l.slug).length; }); }
    function wait(ms) { return new Promise(function (resolve) { setTimeout(resolve, ms); }); }

    async function post(path, fields) {
        var body = new FormData();
        Object.keys(fields || {}).forEach(function (k) { body.append(k, fields[k]); });
        return (await window.site.fetch(base + path, { method: 'POST', body: body })).json();
    }

    // ---- the list ----

    function card(image) {
        var li = make('li', 'quiz-picture-card');
        li.id = 'picture-' + image.id;
        var img = make('img');
        img.src = image.url;
        img.alt = image.alt;
        img.loading = 'lazy';
        var info = make('div');
        info.appendChild(make('strong', '', image.alt));
        if (image.caption) { info.appendChild(make('p', 'hint', image.caption)); }
        var from = [image.credit, image.license, image.commons ? 'Wikimedia Commons' : ''].filter(Boolean).join(', ');
        if (from) { info.appendChild(make('p', 'hint', from)); }
        var note = make('p', 'hint');
        note.setAttribute('role', 'status');
        var actions = make('p', 'quiz-picture-actions');
        var panel = null;
        var toggle = button('Replace', image.alt, function () {
            if (panel) { panel.remove(); panel = null; } else { panel = replacer(image); li.appendChild(panel); panel.querySelector('input').focus(); }
            toggle.setAttribute('aria-expanded', String(!!panel));
        });
        toggle.setAttribute('aria-expanded', 'false');
        var armed = false;
        var remove = button('Remove', image.alt, async function () {
            if (!armed) {
                armed = true;
                remove.textContent = 'Remove for good?';
                remove.setAttribute('aria-label', 'Remove for good: ' + image.alt);
                return;
            }
            remove.disabled = true;
            try {
                await post('/images/' + image.id + '/delete');
            } catch (e) {
                remove.disabled = false;
                note.textContent = e.message;
                note.classList.add('error-msg');
                return;
            }
            images = images.filter(function (i) { return i.id !== image.id; });
            // Don't look again by itself for a lesson whose picture was turned down.
            lessons.forEach(function (l) { if (l.slug === image.lesson) { l.done = true; } });
            drawLesson(image.lesson);
            summary();
        });
        actions.append(toggle, remove);
        info.append(actions, note);
        li.append(img, info);
        return li;
    }

    function replacer(image) {
        var panel = page.querySelector('[data-replace]').content.firstElementChild.cloneNode(true);
        var search = panel.querySelector('[data-search]');
        var upload = panel.querySelector('[data-upload]');
        var results = panel.querySelector('[data-results]');
        var query = search.querySelector('input');
        var note = make('p', 'hint');
        note.setAttribute('role', 'status');
        search.after(note);
        query.value = image.query || '';

        function say(text, isError) {
            note.textContent = text;
            note.classList.toggle('error-msg', !!isError);
        }

        async function during(text, work) {
            if (panel.dataset.busy) { return; }
            panel.dataset.busy = '1';
            panel.querySelectorAll('button').forEach(function (b) { b.disabled = true; });
            say(text);
            try { await work(); } catch (e) { say(e.message, true); }
            delete panel.dataset.busy;
            panel.querySelectorAll('button').forEach(function (b) { b.disabled = false; });
        }

        async function use(fields) {
            var fresh = (await post('/images/' + image.id + '/replace', fields)).image;
            fresh.lesson = image.lesson;
            images = images.map(function (i) { return i.id === image.id ? fresh : i; });
            drawLesson(image.lesson);
            document.getElementById('picture-' + image.id).querySelector('button').focus();
        }

        search.addEventListener('submit', function (event) {
            event.preventDefault();
            during('Searching. This can take a little while when Wikimedia is busy.', async function () {
                var found = (await post('/pictures/search', { q: query.value })).results;
                results.textContent = '';
                found.forEach(function (file) {
                    var li = make('li');
                    var pick = make('button', 'quiz-replace-pick');
                    pick.type = 'button';
                    if (file.thumb) {
                        var img = make('img');
                        img.src = file.thumb;
                        img.alt = '';
                        pick.appendChild(img);
                    }
                    pick.append(make('span', '', file.title), make('span', 'hint', file.author + ', ' + file.license));
                    pick.addEventListener('click', function () {
                        during('Replacing the picture.', function () { return use({ page_id: file.page_id, q: query.value }); });
                    });
                    li.appendChild(pick);
                    results.appendChild(li);
                });
                say(found.length ? 'Choose one to use it.' : 'Nothing found that may be reused. Try fewer or other words.');
            });
        });
        upload.addEventListener('submit', function (event) {
            event.preventDefault();
            var file = upload.querySelector('input[type="file"]').files[0];
            if (!file) { say('Choose a picture.', true); return; }
            during('Uploading.', function () { return use({ picture: file, alt: upload.querySelector('input[type="text"]').value }); });
        });
        return panel;
    }

    function drawLesson(slug) {
        if (slug === null || slug === undefined) { drawLoose(); return; }
        var lesson = lessons.filter(function (l) { return l.slug === slug; })[0];
        var section = document.getElementById('lesson-' + slug);
        if (!lesson || !section) { return; }
        section.textContent = '';
        var title = make('h2', 'quiz-picture-heading');
        var link = make('a', '', lesson.title);
        link.href = page.dataset.read + '/' + slug + '/study';
        title.appendChild(link);
        section.appendChild(title);
        var mine = of(slug);
        if (mine.length) {
            var list = make('ul', 'quiz-picture-list');
            mine.forEach(function (i) { list.appendChild(card(i)); });
            section.appendChild(list);
        } else {
            var line = make('p', 'quiz-picture-actions');
            line.appendChild(make('span', 'hint', lesson.note || (lesson.done ? 'No picture.' : 'Not looked at yet.')));
            if (start && lesson.done) {
                line.appendChild(button('Look again', lesson.title, function () { lesson.done = false; run([lesson]); }));
            }
            section.appendChild(line);
        }
    }

    function drawLoose() {
        var section = document.getElementById('pictures-loose');
        section.textContent = '';
        var loose = images.filter(function (i) { return !i.lesson; });
        if (!loose.length) { return; }
        section.appendChild(make('h2', 'quiz-picture-heading', 'Not in any lesson'));
        var list = make('ul', 'quiz-picture-list');
        loose.forEach(function (i) { list.appendChild(card(i)); });
        section.appendChild(list);
    }

    // ---- finding pictures ----

    function say(text, isError) {
        status.textContent = text;
        status.classList.toggle('error-msg', !!isError);
    }

    function summary() {
        if (!start || running) { return; }
        var left = waiting().length;
        start.hidden = left === 0;
        start.textContent = left === lessons.length ? 'Add images' : 'Add images to ' + left + (left === 1 ? ' lesson' : ' lessons');
    }

    function progress(done, total) {
        var percent = Math.round(100 * done / total);
        bar.querySelector('.progress').style.width = percent + '%';
        bar.setAttribute('aria-valuenow', String(percent));
    }

    async function run(queue) {
        if (running || !queue.length) { return; }
        running = true;
        stopping = false;
        queue = queue.slice();
        var total = queue.length;
        var added = 0;
        var busyInRow = 0;
        var failed = null;       // the last error
        var failedInRow = 0;     // two lessons failing one after the other means it isn't the lesson
        start.hidden = true;
        stop.hidden = false;
        stop.disabled = false;
        bar.hidden = false;
        queue.forEach(function (l) { l.tries = 0; });
        while (queue.length && !stopping) {
            var lesson = queue.shift();
            progress(total - queue.length - 1, total);
            say('Looking at ' + lesson.title + ' (' + (total - queue.length) + ' of ' + total + '). Keep this page open. If you leave, come back and press Add images to carry on.');
            lesson.note = 'Looking…';
            drawLesson(lesson.slug);
            var reply;
            try {
                reply = await post('/pictures/' + lesson.slug + '/find');
            } catch (e) {
                // A dropped connection is like "busy": the server keeps what it found.
                reply = e.status && e.status < 500 ? { status: 'failed', error: e.message } : { status: 'busy' };
            }
            lesson.note = '';
            if (reply.images) {
                images = images.filter(function (i) { return i.lesson !== lesson.slug; }).concat(reply.images);
            }
            if (reply.status === 'done') {
                lesson.done = true;
                added += reply.images.length;
                busyInRow = failedInRow = 0;
            } else if (reply.status === 'busy' && ++lesson.tries < MAX_TRIES) {
                lesson.note = 'Wikimedia is busy. Will try again.';
                queue.push(lesson);
                busyInRow++;
            } else {
                lesson.note = reply.status === 'busy' ? 'Wikimedia stayed too busy. Try again later.' : reply.error;
                if (reply.status === 'failed') { failed = reply.error; failedInRow++; }
            }
            drawLesson(lesson.slug);
            if (failedInRow === 2) { break; }
            if (busyInRow && queue.length && !stopping) {
                say('Wikimedia is busy. Trying again in a moment.');
                await wait(Math.min(30000, 3000 * busyInRow));
            }
        }
        running = false;
        queue.forEach(function (l) { l.note = ''; drawLesson(l.slug); });
        stop.hidden = true;
        bar.hidden = true;
        var text = added === 0 ? 'No pictures added.' : added + (added === 1 ? ' picture' : ' pictures') + ' added. Check that they fit: you can replace or remove any of them.';
        if (failed) { say(failed + (added ? ' ' + text : ''), true); } else { say((stopping ? 'Stopped. ' : '') + text); }
        summary();
    }

    lessons.forEach(function (l) {
        var section = make('section', 'quiz-picture-lesson');
        section.id = 'lesson-' + l.slug;
        holder.appendChild(section);
        drawLesson(l.slug);
    });
    var looseBox = make('section', 'quiz-picture-lesson');
    looseBox.id = 'pictures-loose';
    holder.appendChild(looseBox);
    drawLoose();

    page.querySelector('[data-auto]').hidden = false;
    if (start) {
        start.addEventListener('click', function () { run(waiting()); });
        stop.addEventListener('click', function () { stopping = true; stop.disabled = true; say('Stopping after this lesson.'); });
        summary();
        if (data.start) { run(waiting()); }
    }
    // The cards didn't exist when the browser looked for the address's #picture-….
    var target = /^#picture-[0-9a-f]+$/.test(location.hash) ? document.getElementById(location.hash.slice(1)) : null;
    if (target) { target.scrollIntoView({ block: 'center' }); }
}());
