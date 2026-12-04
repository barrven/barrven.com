(function () {
    var overlay = document.getElementById('contactDialog');
    var form = document.getElementById('contactForm');
    var openBtn = document.getElementById('contactOpen');
    if (!overlay || !form || !openBtn) return;

    var errorEl = form.querySelector('[data-form-error]');
    var successEl = form.querySelector('[data-form-success]');
    var submitBtn = form.querySelector('button[type="submit"]');
    var captchaEl = document.getElementById('contactCaptcha');
    var widgetId = null;
    var token = '';

    function showError(message) {
        errorEl.textContent = message;
        errorEl.hidden = false;
    }

    // Cloudflare Turnstile is loaded only when the dialog is first opened.
    function loadCaptcha() {
        if (widgetId !== null || !captchaEl.dataset.sitekey) return;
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
        document.head.appendChild(script);
    }

    function resetCaptcha() {
        token = '';
        if (widgetId !== null) turnstile.reset(widgetId);
    }

    openBtn.addEventListener('click', function () {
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
