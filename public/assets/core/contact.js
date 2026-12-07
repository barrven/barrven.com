(function () {
    var overlay = document.getElementById('contactDialog');
    var form = document.getElementById('contactForm');
    if (!overlay || !form) return;

    var errorEl = form.querySelector('[data-form-error]');
    var successEl = form.querySelector('[data-form-success]');
    var submitBtn = form.querySelector('button[type="submit"]');
    var captchaEl = document.getElementById('contactCaptcha');
    var token = '';         // the widget's current, unsent token
    var stale = false;      // a token was used: get a new one when it's next needed
    var submitting = false;

    function showError(message) {
        errorEl.textContent = message;
        errorEl.hidden = false;
    }

    // Cloudflare Turnstile is loaded only when the dialog is first opened.
    // site.turnstile loads api.js once per page and renders this box once,
    // however often the dialog is opened, and shares the script with the tier
    // list sign-in widget on those pages.
    function loadCaptcha() {
        if (!captchaEl.dataset.sitekey) return;
        site.turnstile.render(captchaEl, {
            sitekey: captchaEl.dataset.sitekey,
            callback: function (t) { token = t; stale = false; },
            'expired-callback': function () { token = ''; },
            'error-callback': function () { token = ''; }
        }).catch(function () { /* offline or blocked: the next open tries again */ });
    }

    // A token is single-use. Once one has been used, ask for a new one only
    // when the visitor is about to need it (the dialog opens again, or they
    // start typing another message), not straight after a send that may well
    // be their last.
    function refreshCaptcha() {
        if (!stale) return;
        stale = false;
        token = '';
        site.turnstile.reset(captchaEl);
    }

    // The server has verified (and so used up) this token.
    function used(sent) {
        if (token !== sent) return; // the widget has already replaced it
        token = '';
        stale = true;
    }

    // Any [data-contact-open] button (nav bar, home page) opens the dialog.
    document.addEventListener('click', function (event) {
        if (!event.target.closest('[data-contact-open]')) return;
        errorEl.hidden = true;
        successEl.hidden = true;
        site.dialog.open(overlay);
        loadCaptcha();
        refreshCaptcha();
    });

    form.addEventListener('input', refreshCaptcha);

    form.addEventListener('submit', async function (event) {
        event.preventDefault();
        if (submitting) return; // one request at a time: never send a token twice
        errorEl.hidden = true;
        successEl.hidden = true;

        if (!token) {
            showError('Please complete the "I\'m not a robot" check.');
            return;
        }

        submitting = true;
        submitBtn.disabled = true;

        var sent = token;
        var data = {};
        new FormData(form).forEach(function (value, key) { data[key] = value; });
        data.turnstile = sent;

        try {
            await site.postJson(form.dataset.url, data);
            form.reset();
            successEl.hidden = false;
            used(sent);
        } catch (err) {
            showError(err.message);
            // The server refuses bad input, the hourly limit and a missing
            // mail setup before it checks the token, and says so: the token is
            // still good, so the visitor can fix the form and resend without
            // another check. Otherwise it may have been used: get a new one now,
            // since they're still here and likely to retry.
            if (!(err.data && err.data.captcha === 'unused')) {
                used(sent);
                refreshCaptcha();
            }
        } finally {
            submitting = false;
            submitBtn.disabled = false;
        }
    });
})();
