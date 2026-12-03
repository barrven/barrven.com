(function () {
    'use strict';

    // Resume version tabs (IT support / developer / music).
    var tabs = Array.prototype.slice.call(document.querySelectorAll('.resume-tab'));
    function selectTab(tab, focus) {
        tabs.forEach(function (t) {
            var on = t === tab;
            t.classList.toggle('is-active', on);
            t.setAttribute('aria-selected', String(on));
            t.tabIndex = on ? 0 : -1;
            document.getElementById(t.getAttribute('aria-controls')).hidden = !on;
        });
        if (focus) tab.focus();
    }
    // Each tab is a real link (/resume/developer, ...), so the server renders the right one
    // on load; on click we switch in place and update the address bar.
    function remember(tab) { history.pushState({ resume: tab.dataset.resume }, '', tab.href); }
    function tabFor(key) { return tabs.filter(function (t) { return t.dataset.resume === key; })[0]; }
    window.addEventListener('popstate', function () {
        var path = location.pathname.replace(/\/$/, '');
        selectTab(tabs.filter(function (t) { return new URL(t.href).pathname === path; })[0] || tabFor('it'));
    });

    tabs.forEach(function (t, i) {
        t.addEventListener('click', function (event) {
            if (event.metaKey || event.ctrlKey || event.shiftKey || event.button) return;
            event.preventDefault();
            selectTab(t);
            remember(t);
        });
        t.addEventListener('keydown', function (event) {
            var d = { ArrowRight: 1, ArrowLeft: -1 }[event.key];
            if (!d) return;
            event.preventDefault();
            var next = tabs[(i + d + tabs.length) % tabs.length];
            selectTab(next, true);
            remember(next);
        });
    });

    var overlay = document.getElementById('skill-dialog');
    function text(id, value) { document.getElementById(id).textContent = value; }

    function el(tag, cls, txt) {
        var n = document.createElement(tag);
        if (cls) n.className = cls;
        if (txt !== undefined) n.textContent = txt;
        return n;
    }

    // Fill a section's <ul> and show the section only when there are items.
    function fill(id, items, build) {
        var sec = document.getElementById(id);
        var ul = sec.querySelector('ul');
        ul.textContent = '';
        items.forEach(function (it) { ul.appendChild(build(it)); });
        sec.hidden = items.length === 0;
    }

    // Each resume panel has its own skills block with its own filters and sort.
    document.querySelectorAll('.resume-panel').forEach(setupSkills);

    function setupSkills(root) {
    var toggle = root.querySelector('.filter-toggle');
    var panel = root.querySelector('.skill-filters');
    var list = root.querySelector('.skill-list');
    if (!toggle || !panel || !list) return;
    var pills = list.querySelectorAll('.skill-pill');
    var empty = root.querySelector('.skill-empty');

    toggle.addEventListener('click', function () {
        var open = panel.classList.toggle('is-open');
        panel.inert = !open;
        toggle.setAttribute('aria-expanded', String(open));
    });

    function apply() {
        var f = {};
        panel.querySelectorAll('select[data-filter]').forEach(function (s) { f[s.dataset.filter] = s.value; });
        var shown = 0;
        pills.forEach(function (p) {
            var ok = (!f.rating || +p.dataset.rating >= +f.rating)
                && (!f.type || p.dataset.type === f.type)
                && (!f.category || p.dataset.category === f.category);
            var li = p.parentNode;
            clearTimeout(li._t);
            if (ok) {
                shown++;
                if (li.hidden) {
                    li.classList.add('is-fading');
                    li.hidden = false;
                    void li.offsetWidth;
                }
                li.classList.remove('is-fading');
            } else if (!li.hidden) {
                li.classList.add('is-fading');
                li._t = setTimeout(function () { li.hidden = true; }, 250);
            }
        });
        empty.hidden = shown > 0;
    }

    panel.addEventListener('change', function (event) {
        var t = event.target;
        if (t.dataset && t.dataset.filter === 'rating') t.dataset.level = t.value;
        apply();
    });

    var sortKey = 'rating'; // matches the server-rendered default order
    var sortBtns = panel.querySelectorAll('.filter-sort');
    sortBtns.forEach(function (b) {
        b.addEventListener('click', function () {
            sortKey = sortKey === b.dataset.sort ? null : b.dataset.sort;
            sortBtns.forEach(function (o) { o.setAttribute('aria-pressed', String(o.dataset.sort === sortKey)); });
            var items = Array.prototype.slice.call(list.children);
            items.sort(function (a, c) {
                if (!sortKey) return +a.dataset.i - +c.dataset.i;
                var x = a.firstElementChild.dataset[sortKey], y = c.firstElementChild.dataset[sortKey];
                var r = sortKey === 'rating' ? +y - +x : x.localeCompare(y);
                return r || +a.dataset.i - +c.dataset.i;
            });
            items.forEach(function (li) { list.appendChild(li); });
        });
    });

    list.addEventListener('click', function (event) {
        var pill = event.target.closest('.skill-pill');
        if (!pill) return;
        var d = pill.dataset;
        var links = JSON.parse(d.links || '{}');
        var desc = document.getElementById('skill-dialog-desc');

        text('skill-dialog-title', d.title);
        text('skill-dialog-rating', 'Rating: ' + d.rating);
        text('skill-dialog-type', d.type.charAt(0).toUpperCase() + d.type.slice(1) + ' skill');
        text('skill-dialog-category', d.category);
        desc.textContent = d.description;
        desc.hidden = !d.description;

        fill('skill-dialog-jobs', links.jobs || [], function (j) {
            var li = el('li');
            var a = el('a', 'chip chip-link', j.title + ' · ' + j.company);
            a.href = '#job-' + j.id;
            a.setAttribute('data-close-dialog', '');
            li.appendChild(a);
            return li;
        });
        fill('skill-dialog-paras', links.paragraphs || [], function (p) {
            var li = el('li');
            var a = el('a', null, p.text);
            a.href = '#job-' + p.job;
            a.setAttribute('data-close-dialog', '');
            li.appendChild(a);
            li.appendChild(el('span', 'muted', p.title));
            return li;
        });
        fill('skill-dialog-keywords', links.keywords || [], function (k) { return el('li', 'chip', k); });

        site.dialog.open(overlay);
    });
    }
})();
