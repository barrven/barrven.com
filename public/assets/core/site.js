// Shared behaviour for every page: the mobile nav toggle, site.fetch(), a
// fetch() wrapper that sends the CSRF token so POST requests are accepted,
// dialogs, and site.turnstile, the single Cloudflare Turnstile loader.
(function () {
    'use strict';

    var tokenMeta = document.querySelector('meta[name="csrf-token"]');
    var csrfToken = tokenMeta ? tokenMeta.getAttribute('content') : '';

    /**
     * Same as fetch(), plus: sends the CSRF token header, asks for JSON, and
     * rejects with an Error (message from the server's "error" field when
     * there is one, the whole JSON reply in error.data) on any non-2xx response.
     */
    async function siteFetch(url, options) {
        options = options || {};
        var headers = new Headers(options.headers || {});
        headers.set('X-CSRF-Token', csrfToken);
        if (!headers.has('Accept')) headers.set('Accept', 'application/json');

        var response = await fetch(url, Object.assign({}, options, {
            headers: headers,
            credentials: 'same-origin'
        }));

        if (!response.ok) {
            var message = 'Request failed (HTTP ' + response.status + ')';
            var body = null;
            try {
                body = await response.json();
                if (body && body.error) message = body.error;
            } catch (e) { /* not JSON */ }
            var error = new Error(message);
            error.status = response.status;
            error.data = (body && typeof body === 'object') ? body : {};
            throw error;
        }

        return response;
    }

    /** POST a JS object as JSON and return the parsed JSON reply. */
    async function postJson(url, data) {
        var response = await siteFetch(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(data || {})
        });
        return response.json();
    }

    // ---- Dialogs ----
    // Markup: <div class="dialog-overlay" id="x" hidden><div class="dialog">...
    // Any [data-close-dialog] inside closes it, as do Escape and a click on
    // the dimmed backdrop.
    // On phones the on-screen keyboard shrinks only the visual viewport, so a
    // fixed overlay would stay full height behind it and hide the dialog's
    // buttons. Keep open overlays sized to what is actually visible.
    function fitDialogs() {
        var vv = window.visualViewport;
        document.querySelectorAll('.dialog-overlay:not([hidden])').forEach(function (overlay) {
            if (vv) {
                overlay.style.top = vv.offsetTop + 'px';
                overlay.style.bottom = 'auto';
                overlay.style.height = vv.height + 'px';
            }
        });
    }
    if (window.visualViewport) {
        window.visualViewport.addEventListener('resize', fitDialogs);
        window.visualViewport.addEventListener('scroll', fitDialogs);
    }

    var dialog = {
        open: function (overlay) {
            clearTimeout(overlay._t);
            overlay.classList.remove('is-closing');
            overlay.hidden = false;
            fitDialogs();
            var first = overlay.querySelector('input, select, textarea, button:not(.dialog-close)');
            if (first) first.focus();
        },
        close: function (overlay) {
            if (overlay.hidden) return;
            overlay.classList.add('is-closing');
            clearTimeout(overlay._t);
            overlay._t = setTimeout(function () {
                overlay.hidden = true;
                overlay.classList.remove('is-closing');
                overlay.style.top = overlay.style.bottom = overlay.style.height = '';
            }, 150);
        }
    };

    document.addEventListener('click', function (event) {
        var closer = event.target.closest('[data-close-dialog]');
        if (closer) {
            dialog.close(closer.closest('.dialog-overlay'));
        } else if (event.target.classList && event.target.classList.contains('dialog-overlay')) {
            dialog.close(event.target);
        }
    });

    document.addEventListener('keydown', function (event) {
        if (event.key !== 'Escape') return;
        document.querySelectorAll('.dialog-overlay:not([hidden])').forEach(dialog.close);
    });

    // ---- Cloudflare Turnstile ----
    // The one way to put a Turnstile widget on a page. The contact dialog (on
    // every page) and the tier list sign-in forms both use it, so api.js is
    // injected at most once per page and each box gets at most one widget, no
    // matter how often or in what order they ask. Never inject api.js or set
    // its onload callback anywhere else: two loaders on one page load the
    // script twice and the second one takes over the first one's callback.
    var turnstileReady = null;

    function loadTurnstile() {
        if (turnstileReady) return turnstileReady;
        if (window.turnstile) return (turnstileReady = Promise.resolve(window.turnstile));

        turnstileReady = new Promise(function (resolve, reject) {
            window.siteTurnstileLoaded = function () { resolve(window.turnstile); };
            var script = document.createElement('script');
            script.src = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit&onload=siteTurnstileLoaded';
            script.async = true;
            // Offline or blocked: forget this attempt so a later call can retry.
            script.onerror = function () {
                script.remove();
                turnstileReady = null;
                reject(new Error('The "I\'m not a robot" check could not load.'));
            };
            document.head.appendChild(script);
        });
        return turnstileReady;
    }

    var turnstileApi = {
        /** Render a widget into box once; later calls return the same promise of its widget id. */
        render: function (box, options) {
            if (box._turnstile) return box._turnstile;
            // Match the site's colour theme unless the caller chose one.
            options = Object.assign({ theme: document.documentElement.getAttribute('data-scheme') === 'light' ? 'light' : 'dark' }, options);
            var pending = loadTurnstile().then(function (ts) {
                box._turnstileId = ts.render(box, options);
                return box._turnstileId;
            });
            box._turnstile = pending;
            pending.catch(function () {
                if (box._turnstile === pending) box._turnstile = null;
            });
            return pending;
        },
        /**
         * Get a fresh token for box's widget. Does nothing while the widget is
         * still loading: it will start with a fresh token anyway, and resetting
         * it as soon as it appears would run the check twice.
         */
        reset: function (box) {
            if (box._turnstileId != null && window.turnstile) window.turnstile.reset(box._turnstileId);
        }
    };

    window.site = { fetch: siteFetch, postJson: postJson, csrfToken: csrfToken, dialog: dialog, turnstile: turnstileApi };

    // ---- Mobile nav ----
    document.addEventListener('DOMContentLoaded', function () {
        // Projects dropdown
        var ddToggle = document.querySelector('.nav-dropdown-toggle');
        var ddMenu = document.getElementById('projectsMenu');
        if (ddToggle && ddMenu) {
            var setDropdown = function (open) {
                ddMenu.hidden = !open;
                ddToggle.setAttribute('aria-expanded', String(open));
            };
            ddToggle.addEventListener('click', function (event) {
                event.stopPropagation();
                setDropdown(ddMenu.hidden);
            });
            document.addEventListener('click', function (event) {
                if (!ddMenu.hidden && !ddMenu.contains(event.target)) setDropdown(false);
            });
            document.addEventListener('keydown', function (event) {
                if (event.key === 'Escape' && !ddMenu.hidden) {
                    setDropdown(false);
                    ddToggle.focus();
                }
            });
        }

        var toggle = document.getElementById('navToggle');
        var list = document.getElementById('navLinks');
        if (!toggle || !list) return;

        toggle.addEventListener('click', function () {
            var isOpen = list.classList.toggle('open');
            toggle.classList.toggle('open', isOpen);
            toggle.setAttribute('aria-expanded', String(isOpen));
        });
    });
})();
