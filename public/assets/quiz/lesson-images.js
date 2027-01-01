// The Pictures box on a course's edit page: uploads, edits and deletes pictures, and puts
// their tags, ![description](image/<id>), in the text. Nothing shows in a lesson until the
// course itself is saved.
(function () {
    'use strict';

    var box = document.getElementById('quiz-pictures');
    var text = document.getElementById('text');
    if (!box || !text) return;

    var images = JSON.parse(box.getAttribute('data-images'));
    var list = box.querySelector('[data-list]');
    var heading = box.querySelector('[data-heading]');
    var submit = box.querySelector('[data-submit]');
    var cancel = box.querySelector('[data-cancel]');
    var status = box.querySelector('[data-status]');
    var place = document.getElementById('picture-place');
    var file = document.getElementById('picture-file');
    var fields = {};
    ['alt', 'caption', 'credit', 'source'].forEach(function (name) { fields[name] = document.getElementById('picture-' + name); });
    var editing = null;        // the picture being edited, or null when adding
    var cursorPlaced = false;  // the author has clicked in the text, so its cursor means something

    function say(message, isError) {
        status.textContent = message;
        status.classList.toggle('error-msg', !!isError);
    }

    // ---- The text ----

    /** Every "#" and "##" heading, where its text starts, and whether it is a lesson, read the way CourseBuilder does. */
    function headings() {
        var found = [];
        var fenced = false;
        var at = 0;
        text.value.split('\n').forEach(function (line) {
            at += line.length + 1;
            if (/^\s*(```|~~~)/.test(line)) fenced = !fenced;
            var m = fenced ? null : /^(#{1,2})[ \t]+(.+?)(?:[ \t]+#+)?[ \t]*$/.exec(line);
            if (m) found.push({ level: m[1].length, title: m[2], start: at });
        });
        // A "#" followed by a "##" is a section; with text of its own it is a lesson.
        found.forEach(function (h, i) { h.lesson = h.level === 2 || !found[i + 1] || found[i + 1].level === 1; });
        return found;
    }

    function lessons() { return headings().filter(function (h) { return h.lesson; }); }

    /** The end of the line the cursor is in, moved out of a code block and into a lesson. */
    function cursorSpot() {
        var value = text.value;
        var at = value.indexOf('\n', text.selectionStart);
        if (at < 0) at = value.length;
        while (at < value.length && (value.slice(0, at).match(/^\s*(```|~~~)/gm) || []).length % 2) {
            at = value.indexOf('\n', at + 1);
            if (at < 0) at = value.length;
        }
        var all = headings();
        var before = all.filter(function (h) { return h.start <= at + 1; });
        if (!all.length || (before.length && before[before.length - 1].lesson)) return at;
        // Text before the first lesson, or right under a section, belongs to no lesson.
        return all.filter(function (h) { return h.lesson && h.start > at; })[0].start;
    }

    function tagPattern(id) { return new RegExp('!\\[[^\\]]*\\]\\(image/' + id + '\\)', 'g'); }

    function tag(image) { return '![' + image.alt.replace(/[\[\]\\]/g, ' ').trim() + '](image/' + image.id + ')'; }

    function lessonOf(image) {
        var at = text.value.search(tagPattern(image.id));
        if (at < 0) return null;
        var before = lessons().filter(function (l) { return l.start <= at; });
        return before.length ? before[before.length - 1].title : 'the text';
    }

    function fillPlaces() {
        var chosen = place.value;
        place.textContent = '';
        function option(value, label) {
            var o = document.createElement('option');
            o.value = value;
            o.textContent = label;
            place.appendChild(o);
        }
        if (cursorPlaced) option('cursor', 'Where the cursor is in the text');
        var all = lessons();
        all.forEach(function (l, i) { option(String(i), 'Start of: ' + l.title); });
        if (!all.length) option('start', 'Start of the text');
        if (Array.prototype.some.call(place.options, function (o) { return o.value === chosen; })) place.value = chosen;
    }

    function insert(image, where) {
        var value = text.value;
        var at = where === 'cursor' ? cursorSpot() : (where === 'start' ? 0 : lessons()[Number(where)].start);
        var head = value.slice(0, at).replace(/\n+$/, '');
        var tail = value.slice(at).replace(/^\n+/, '');
        var start = head ? head.length + 2 : 0;
        text.value = (head ? head + '\n\n' : '') + tag(image) + '\n\n' + tail;
        text.focus();
        text.setSelectionRange(start, start + tag(image).length);
        cursorPlaced = true;
    }

    // ---- The list ----

    function button(label, name, onClick) {
        var b = document.createElement('button');
        b.type = 'button';
        b.className = 'btn btn-secondary btn-sm';
        b.textContent = label;
        b.setAttribute('aria-label', label + ': ' + name);
        b.addEventListener('click', onClick);
        return b;
    }

    function draw() {
        list.textContent = '';
        images.forEach(function (image) {
            var li = document.createElement('li');
            var img = document.createElement('img');
            img.src = image.url;
            img.alt = '';
            img.loading = 'lazy';
            var info = document.createElement('div');
            var name = document.createElement('strong');
            name.textContent = image.alt;
            var where = document.createElement('p');
            where.className = 'hint';
            var lesson = lessonOf(image);
            where.textContent = lesson === null ? 'Not in the text' : 'In: ' + lesson;
            var actions = document.createElement('p');
            actions.className = 'quiz-picture-actions';
            if (lesson === null) {
                actions.appendChild(button('Put in text', image.alt, function () {
                    insert(image, place.value);
                    refresh();
                    say('Added to the text. Save the course to show it in the lesson.');
                }));
            }
            actions.appendChild(button('Edit', image.alt, function () { edit(image); }));
            var armed = false;
            var del = button('Delete', image.alt, function () {
                if (!armed) {
                    armed = true;
                    del.textContent = 'Delete for good?';
                    del.setAttribute('aria-label', 'Delete for good: ' + image.alt);
                    return;
                }
                remove(image, del);
            });
            actions.appendChild(del);
            info.append(name, where, actions);
            li.append(img, info);
            list.appendChild(li);
        });
    }

    function refresh() { fillPlaces(); draw(); }

    function edit(image) {
        editing = image;
        Object.keys(fields).forEach(function (name) { fields[name].value = image ? image[name] : ''; });
        file.value = '';
        heading.textContent = image ? 'Edit picture details' : 'Add a picture';
        submit.textContent = image ? 'Save details' : 'Add picture';
        cancel.hidden = !image;
        box.querySelectorAll('[data-new-only]').forEach(function (el) { el.hidden = !!image; });
        say('');
        if (image) fields.alt.focus();
    }

    // ---- The server ----

    async function send() {
        if (submit.disabled) return;
        var target = editing;
        if (!target && !file.files.length) { say('Choose a picture.', true); file.focus(); return; }
        if (!fields.alt.value.trim()) { say('Describe the picture, for people who can\'t see it.', true); fields.alt.focus(); return; }

        var data = new FormData();
        Object.keys(fields).forEach(function (name) { data.append(name, fields[name].value); });
        if (!target) data.append('picture', file.files[0]);
        submit.disabled = true;
        say(target ? 'Saving...' : 'Uploading...');
        try {
            var url = box.getAttribute('data-url') + (target ? '/' + target.id : '');
            var image = (await (await window.site.fetch(url, { method: 'POST', body: data })).json()).image;
            if (target) {
                images = images.map(function (i) { return i.id === image.id ? image : i; });
                text.value = text.value.replace(tagPattern(image.id), function () { return tag(image); });
            } else {
                images.push(image);
                insert(image, place.value);
            }
            edit(null);
            refresh();
            say(target ? 'Details saved.' : 'Added to the text. Save the course to show it in the lesson.');
        } catch (e) {
            say(e.message, true);
        }
        submit.disabled = false;
    }

    async function remove(image, del) {
        del.disabled = true;
        try {
            await window.site.fetch(box.getAttribute('data-url') + '/' + image.id + '/delete', { method: 'POST' });
        } catch (e) {
            del.disabled = false;
            say(e.message, true);
            return;
        }
        images = images.filter(function (i) { return i.id !== image.id; });
        var inText = lessonOf(image) !== null;
        text.value = text.value.replace(tagPattern(image.id), '').replace(/\n{3,}/g, '\n\n');
        if (editing === image) edit(null);
        refresh();
        say(inText ? 'Deleted. Save the course to take it out of the lesson text too.' : 'Deleted.');
    }

    submit.addEventListener('click', send);
    cancel.addEventListener('click', function () { edit(null); });
    box.addEventListener('keydown', function (event) {
        // Enter in one of these fields means "add picture", not "save the course".
        if (event.key === 'Enter' && event.target.tagName === 'INPUT' && event.target.type !== 'file') {
            event.preventDefault();
            send();
        }
    });
    text.addEventListener('focus', function () { cursorPlaced = true; });
    text.addEventListener('change', refresh);
    text.addEventListener('blur', fillPlaces);

    box.hidden = false;
    refresh();
}());
