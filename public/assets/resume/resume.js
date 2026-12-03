(function () {
    'use strict';

    var toggle = document.getElementById('skills-filter-toggle');
    var panel = document.getElementById('skills-filters');
    var list = document.getElementById('skill-list');
    var pills = list.querySelectorAll('.skill-pill');
    var overlay = document.getElementById('skill-dialog');
    var empty = document.getElementById('skill-empty');
    if (!toggle || !panel) return;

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

    var sortKey = null;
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

    list.addEventListener('click', function (event) {
        var pill = event.target.closest('.skill-pill');
        if (!pill) return;
        var d = pill.dataset;
        var links = JSON.parse(d.links || '{}');
        var desc = document.getElementById('skill-dialog-desc');

        text('skill-dialog-title', d.title);
        var rating = document.getElementById('skill-dialog-rating');
        rating.textContent = '';
        rating.dataset.rating = d.rating;
        rating.setAttribute('aria-label', 'Rating ' + d.rating + ' of 5');
        for (var i = 1; i <= 5; i++) rating.appendChild(el('i', i <= +d.rating ? 'on' : ''));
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
})();
