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

    panel.addEventListener('change', apply);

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

    list.addEventListener('click', function (event) {
        var pill = event.target.closest('.skill-pill');
        if (!pill) return;
        var d = pill.dataset;
        var desc = document.getElementById('skill-dialog-desc');
        text('skill-dialog-title', d.title);
        text('skill-dialog-rating', d.rating);
        text('skill-dialog-type', d.type.charAt(0).toUpperCase() + d.type.slice(1));
        text('skill-dialog-category', d.category);
        desc.textContent = d.description;
        desc.hidden = !d.description;
        site.dialog.open(overlay);
    });
})();
