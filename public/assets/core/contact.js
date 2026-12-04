(function () {
    var overlay = document.getElementById('contactDialog');
    var form = document.getElementById('contactForm');
    if (!overlay || !form) return;

    var errorEl = form.querySelector('[data-form-error]');
    var successEl = form.querySelector('[data-form-success]');
    var submitBtn = form.querySelector('button[type="submit"]');
    var captchaEl = document.getElementById('contactCaptcha');
    var widgetId = null;
    var captchaRequested = false;
    var token = '';

    function showError(message) {
        errorEl.textContent = message;
        errorEl.hidden = false;
    }

    // Cloudflare Turnstile is loaded only when the dialog is first opened.
    // Guard on the request, not on widgetId: widgetId is only set once the
    // script has loaded, so reopening the dialog before then would inject
    // api.js a second time and render a second widget into the same box.
    function loadCaptcha() {
        if (captchaRequested || !captchaEl.dataset.sitekey) return;
        captchaRequested = true;
        window.onTurnstileLoad = function () {
            widgetId = turnstile.render(captchaEl, {
                sitekey: captchaEl.dataset.sitekey,
                callback: function (t) { token = t; },
                'expired-callback': function () { token = ''; },
                'error-callback': function () { token = ''; }
            });
        };
        var script = document.createElement('script');
        script.src = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit&onload=onTurnstileLoad';
        script.async = true;
        // If it fails (offline, blocked), let the next open try again.
        script.onerror = function () {
            script.remove();
            captchaRequested = false;
        };
        document.head.appendChild(script);
    }

    function resetCaptcha() {
        token = '';
        if (widgetId !== null) turnstile.reset(widgetId);
    }

    // Any [data-contact-open] button (nav bar, home page) opens the dialog.
    document.addEventListener('click', function (event) {
        if (!event.target.closest('[data-contact-open]')) return;
        errorEl.hidden = true;
        successEl.hidden = true;
        site.dialog.open(overlay);
        loadCaptcha();
    });

    form.addEventListener('submit', async function (event) {
        event.preventDefault();
        errorEl.hidden = true;
        successEl.hidden = true;

        if (!token) {
            showError('Please complete the "I\'m not a robot" check.');
            return;
        }

        submitBtn.disabled = true;

        var data = {};
        new FormData(form).forEach(function (value, key) { data[key] = value; });
        data.turnstile = token;

        try {
            await site.postJson(form.dataset.url, data);
            form.reset();
            successEl.hidden = false;
        } catch (err) {
            showError(err.message);
        } finally {
            // A token is single-use, so always get a fresh one.
            resetCaptcha();
            submitBtn.disabled = false;
        }
    });
})();
