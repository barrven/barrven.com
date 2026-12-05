// Cloudflare Turnstile on the tier list sign-in forms (log in, register,
// forgot password). The widget, rendered inside the form, puts its token in a
// hidden "cf-turnstile-response" input and the form posts normally.
//
// A token can be verified only once, and every page load renders a new
// widget, so this script stops the form from being sent when the server would
// throw the token away or refuse it before even checking it:
// - before the check has produced a token (the server would just say "please
//   complete the check" and the reload would run a new one);
// - a second time while the first submit is on its way (double click, Enter
//   twice), which would reuse the token and fail;
// - with passwords that don't match on the register form.
// It also gets a fresh token when the page comes back from the back/forward
// cache after it was sent, instead of resending the used one.
(function () {
    'use strict';

    // Register: catch a mismatched confirmation before the round trip.
    var password = document.getElementById('password');
    var password2 = document.getElementById('password2');
    if (password && password2) {
        var syncConfirm = function () {
            password2.setCustomValidity(
                password2.value !== '' && password.value !== password2.value ? 'The two passwords do not match.' : ''
            );
        };
        password.addEventListener('input', syncConfirm);
        password2.addEventListener('input', syncConfirm);
    }

    var boxes = Array.prototype.slice.call(document.querySelectorAll('[data-turnstile]'))
        .filter(function (box) { return box.dataset.sitekey && box.closest('form'); });

    boxes.forEach(function (box) {
        var form = box.closest('form');
        var submitBtn = form.querySelector('button[type="submit"]');
        var errorEl = form.querySelector('[data-turnstile-error]');
        var token = '';
        var submitting = false;

        function showError(message) {
            if (!errorEl) return;
            errorEl.textContent = message;
            errorEl.hidden = message === '';
        }

        site.turnstile.render(box, {
            sitekey: box.dataset.sitekey,
            callback: function (t) { token = t; showError(''); },
            'expired-callback': function () { token = ''; },
            'error-callback': function () { token = ''; }
        }).catch(function (err) {
            showError(err.message + ' Check your connection and reload the page.');
        });

        form.addEventListener('submit', function (event) {
            if (submitting) {
                event.preventDefault();
                return;
            }
            if (!token) {
                event.preventDefault();
                showError('Please complete the "I\'m not a robot" check.');
                return;
            }
            submitting = true;
            if (submitBtn) submitBtn.disabled = true;
        });

        window.addEventListener('pageshow', function (event) {
            // Back/forward cache: the page is restored as it was when the form
            // was sent, so the token in it has been used. Only then reset.
            if (!event.persisted || !submitting) return;
            submitting = false;
            if (submitBtn) submitBtn.disabled = false;
            token = '';
            site.turnstile.reset(box);
        });
    });
})();
