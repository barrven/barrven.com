// Counts page views and time on page for the site's own visitor stats (shown on
// /admin). First-party, no third parties. This script stores nothing itself:
// what the server keeps depends on the cookie banner (Core\Consent). After
// "Accept" the visitor cookie identifies returning visitors and the IP address
// is kept; otherwise the server counts the visit with a hash whose salt
// changes daily, and stores no IP.
//
// Skipped for automated browsers, error pages, admin pages, and browsers the
// owner has excluded with the button on /admin.
(function () {
    'use strict';

    var IDLE_MS = 120000; // time on page pauses after 2 minutes with no scroll, click, key or touch
    var EXCLUDE_KEY = 'barrven:exclude-stats';

    var meta = document.querySelector('meta[name="csrf-token"]');
    if (!meta || !navigator.sendBeacon || navigator.webdriver) return;
    if (/^\/admin(\/|$)/.test(location.pathname)) return;
    try {
        if (localStorage.getItem(EXCLUDE_KEY) === '1') return;
    } catch (e) { /* storage blocked: count as normal */ }

    var token = meta.getAttribute('content');
    var view = null;

    function randomId() {
        var bytes = new Uint8Array(12);
        crypto.getRandomValues(bytes);
        return Array.prototype.map.call(bytes, function (b) {
            return (b < 16 ? '0' : '') + b.toString(16);
        }).join('');
    }

    function send(fields) {
        var data = new FormData();
        data.append('_csrf', token);
        Object.keys(fields).forEach(function (key) { data.append(key, fields[key]); });
        try {
            navigator.sendBeacon('/visit', data);
        } catch (e) { /* never break the page over stats */ }
    }

    function scrollDepth() {
        var total = Math.max(document.documentElement.scrollHeight, document.body ? document.body.scrollHeight : 0);
        if (total <= 0) return 100;
        return Math.min(100, Math.round((window.scrollY + window.innerHeight) / total * 100));
    }

    // Engaged time: counted while the tab is visible, up to IDLE_MS after the last input.
    function pause() {
        if (view.start === null) return;
        var end = Math.min(Date.now(), view.lastActive + IDLE_MS);
        if (end > view.start) view.engaged += end - view.start;
        view.start = null;
    }

    function resume() {
        if (document.visibilityState !== 'visible' || view.start !== null) return;
        view.start = view.lastActive = Date.now();
    }

    function activity() {
        if (!view) return;
        if (view.start !== null && Date.now() - view.lastActive > IDLE_MS) pause(); // back after being idle
        if (view.start === null) resume();
        else view.lastActive = Date.now();
    }

    function flush() {
        if (!view) return;
        pause();
        var engaged = Math.round(view.engaged);
        if (engaged === view.sentEngaged && view.scroll === view.sentScroll) return;
        view.sentEngaged = engaged;
        view.sentScroll = view.scroll;
        send({ t: 'leave', id: view.id, e: engaged, s: view.scroll });
    }

    function startView(referrer) {
        view = { id: randomId(), engaged: 0, start: null, lastActive: 0, scroll: scrollDepth(), sentEngaged: -1, sentScroll: -1 };
        var params = new URLSearchParams(location.search);
        send({
            t: 'view',
            id: view.id,
            p: location.pathname,
            r: referrer,
            ti: document.title,
            w: (window.screen && screen.width) || 0,
            tp: navigator.maxTouchPoints > 0 ? 1 : 0,
            us: params.get('utm_source') || params.get('ref') || '',
            um: params.get('utm_medium') || '',
            uc: params.get('utm_campaign') || ''
        });
        resume();
    }

    function begin() {
        if (document.querySelector('.error-page')) return; // 404s and errors aren't page views
        startView(document.referrer);

        var queued = false;
        window.addEventListener('scroll', function () {
            if (queued) return;
            queued = true;
            requestAnimationFrame(function () {
                queued = false;
                if (!view) return;
                view.scroll = Math.max(view.scroll, scrollDepth());
                activity();
            });
        }, { passive: true });
        ['pointerdown', 'pointermove', 'keydown', 'touchstart', 'wheel'].forEach(function (type) {
            window.addEventListener(type, activity, { passive: true });
        });

        document.addEventListener('visibilitychange', function () {
            if (document.visibilityState === 'hidden') flush();
            else resume();
        });
        window.addEventListener('pagehide', flush);
        window.addEventListener('pageshow', function (event) {
            if (event.persisted) startView(''); // restored by Back/Forward: a new view of this page
        });
    }

    if (document.prerendering) {
        document.addEventListener('prerenderingchange', begin, { once: true });
    } else {
        begin();
    }
})();
