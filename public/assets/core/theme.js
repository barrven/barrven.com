// Colour themes (Core\Theme, src/templates/theme-picker.php).
//
// Loaded in <head> without defer, before the stylesheets, so the first part
// runs before the page paints: when the visitor hasn't picked a theme
// (data-theme-choice="system") it swaps in the light system theme if the
// device prefers light. The server already rendered everything else.
//
// The rest wires the header's picker once the page has loaded: a choice is
// applied at once (loading that theme's stylesheet first if the page doesn't
// have it) and saved with POST /theme, which sets the cookie. Other scripts
// can listen for the "barrven:theme" event ({ theme, scheme }) on document.
(function () {
    'use strict';

    var root = document.documentElement;
    var media = window.matchMedia ? window.matchMedia('(prefers-color-scheme: light)') : null;
    var COOKIE = 'barrven_theme';

    function systemTheme() {
        var light = !!(media && media.matches);
        return { id: root.getAttribute(light ? 'data-theme-light' : 'data-theme-dark'), scheme: light ? 'light' : 'dark' };
    }

    function choice() {
        return root.getAttribute('data-theme-choice') || 'system';
    }

    function set(id, scheme) {
        if (root.getAttribute('data-theme') === id) return;
        root.setAttribute('data-theme', id);
        root.setAttribute('data-scheme', scheme);
        document.dispatchEvent(new CustomEvent('barrven:theme', { detail: { theme: id, scheme: scheme } }));
    }

    // ---- Before first paint ----
    if (choice() === 'system') {
        var initial = systemTheme();
        set(initial.id, initial.scheme);
    }

    // ---- The picker ----
    document.addEventListener('DOMContentLoaded', function () {
        var picker = document.querySelector('[data-theme-picker]');
        if (!picker) return;
        var form = picker.querySelector('[data-theme-form]');
        var buttons = form.querySelectorAll('button[name="theme"]');
        var themes = {};
        buttons.forEach(function (button) {
            if (button.value !== 'system') themes[button.value] = button.dataset;
        });

        var loading = {};
        function loadSheet(id) {
            if (loading[id]) return loading[id];
            if (document.querySelector('link[data-theme-css="' + id + '"]')) return (loading[id] = Promise.resolve());
            loading[id] = new Promise(function (resolve) {
                var link = document.createElement('link');
                link.rel = 'stylesheet';
                link.href = themes[id].href;
                link.setAttribute('data-theme-css', id);
                link.onload = link.onerror = function () { resolve(); };
                document.head.appendChild(link);
            });
            return loading[id];
        }

        function setThemeColor(id) {
            document.querySelectorAll('meta[name="theme-color"]').forEach(function (meta) { meta.remove(); });
            var meta = document.createElement('meta');
            meta.name = 'theme-color';
            meta.content = themes[id].bg;
            document.head.appendChild(meta);
        }

        function apply(value) {
            if (value !== 'system' && !themes[value]) value = 'system';
            root.setAttribute('data-theme-choice', value);
            buttons.forEach(function (button) {
                button.setAttribute('aria-pressed', String(button.value === value));
            });

            var target = value === 'system' ? systemTheme() : { id: value, scheme: themes[value].scheme };
            var needed = value === 'system'
                ? [root.getAttribute('data-theme-dark'), root.getAttribute('data-theme-light')]
                : [value];
            return Promise.all(needed.map(loadSheet)).then(function () {
                if (choice() !== value) return; // a later choice won
                set(target.id, target.scheme);
                setThemeColor(target.id);
            });
        }

        // The device switched between light and dark.
        if (media) {
            media.addEventListener('change', function () {
                if (choice() === 'system') apply('system');
            });
        }

        // Back/forward cache: this page may predate a choice made on another page.
        window.addEventListener('pageshow', function (event) {
            if (!event.persisted) return;
            var match = document.cookie.match(new RegExp('(?:^|; )' + COOKIE + '=([^;]*)'));
            var saved = match ? decodeURIComponent(match[1]) : 'system';
            if (saved !== choice()) apply(saved);
        });

        function close() {
            picker.open = false;
        }

        form.addEventListener('submit', function (event) {
            var value = event.submitter && event.submitter.value;
            if (!value || !window.fetch) return; // let the form post normally

            event.preventDefault();
            apply(value);
            close();
            picker.querySelector('summary').focus();

            var data = new FormData(form);
            data.set('theme', value);
            fetch(form.action, {
                method: 'POST',
                body: data,
                headers: { 'Accept': 'application/json' },
                credentials: 'same-origin'
            }).catch(function () { /* offline: the theme still applies to this page */ });
        });

        document.addEventListener('click', function (event) {
            if (picker.open && !picker.contains(event.target)) close();
        });
        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && picker.open) {
                close();
                picker.querySelector('summary').focus();
            }
        });
    });
})();
