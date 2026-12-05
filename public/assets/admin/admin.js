// Admin dashboard: tooltips for the stats charts, and the switch that stops
// visits from this browser being counted (read by core/visit.js).
(function () {
    'use strict';

    // ---- Chart tooltips ----
    // Each day/hour column (.chart-band) carries data-tip-label and data-tip,
    // a JSON list of [series name, value, "line"|"column"]. Built with
    // textContent only; the same numbers are in the table under the chart.
    var tip = document.createElement('div');
    tip.className = 'chart-tip';
    tip.hidden = true;
    tip.setAttribute('aria-hidden', 'true');
    document.body.appendChild(tip);
    var active = null;

    function show(band) {
        if (band === active) return;
        if (!band.hasAttribute('data-tip')) { // an hour still to come
            hide();
            return;
        }
        var rows;
        try {
            rows = JSON.parse(band.getAttribute('data-tip') || '[]');
        } catch (e) {
            return;
        }
        if (active) active.classList.remove('is-active');
        active = band;
        band.classList.add('is-active');

        tip.textContent = '';
        var label = document.createElement('div');
        label.className = 'chart-tip-label';
        label.textContent = band.getAttribute('data-tip-label') || '';
        tip.appendChild(label);
        rows.forEach(function (row) {
            var line = document.createElement('div');
            line.className = 'chart-tip-row';
            var key = document.createElement('i');
            key.className = 'key key-' + (row[2] === 'line' ? 'line' : 'column');
            var value = document.createElement('strong');
            value.textContent = Number(row[1]).toLocaleString();
            var name = document.createElement('span');
            name.textContent = row[0];
            line.appendChild(key);
            line.appendChild(value);
            line.appendChild(name);
            tip.appendChild(line);
        });

        tip.hidden = false;
        place();
    }

    // Above the plot, centred on the column, kept inside the window.
    function place() {
        if (!active) return;
        var band = active;
        var box = band.getBoundingClientRect();
        var plot = band.closest('.chart-plot').getBoundingClientRect();
        var x = box.left + box.width / 2 - tip.offsetWidth / 2;
        x = Math.max(8, Math.min(x, window.innerWidth - tip.offsetWidth - 8));
        var y = plot.top - tip.offsetHeight - 8;
        if (y < 8) y = plot.bottom + 8;
        tip.style.left = x + 'px';
        tip.style.top = y + 'px';
    }

    function hide() {
        if (active) active.classList.remove('is-active');
        active = null;
        tip.hidden = true;
    }

    document.querySelectorAll('.chart-bands').forEach(function (bands) {
        bands.addEventListener('pointermove', function (event) {
            var band = event.target.closest('.chart-band');
            if (band) show(band);
        });
        bands.addEventListener('pointerdown', function (event) {
            var band = event.target.closest('.chart-band');
            if (band) show(band);
        });
        bands.addEventListener('pointerleave', hide);
    });
    window.addEventListener('scroll', place, { passive: true });

    // ---- "Don't count this browser" ----
    var EXCLUDE_KEY = 'barrven:exclude-stats';
    var button = document.querySelector('[data-exclude-stats]');
    var status = document.querySelector('[data-exclude-status]');
    if (!button || !status) return;

    function excluded() {
        try {
            return localStorage.getItem(EXCLUDE_KEY) === '1';
        } catch (e) {
            return null; // storage blocked: the switch can't work here
        }
    }

    function render() {
        var state = excluded();
        if (state === null) return;
        button.hidden = false;
        status.textContent = state
            ? 'Visits from this browser are not counted.'
            : 'Visits from this browser are counted when you are signed out.';
        button.textContent = state ? 'Count this browser again' : 'Stop counting this browser';
    }

    button.addEventListener('click', function () {
        try {
            if (excluded()) localStorage.removeItem(EXCLUDE_KEY);
            else localStorage.setItem(EXCLUDE_KEY, '1');
        } catch (e) { /* storage blocked */ }
        render();
    });
    render();
})();
