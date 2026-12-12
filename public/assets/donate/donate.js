// Donate page: preset buttons, validation, and the hop to Stripe-hosted Checkout.
// The page works without this script (the form posts and shows a "Continue" link).
(function () {
    'use strict';

    var form = document.querySelector('[data-donate-form]');
    if (!form) return;

    var amount = form.querySelector('#donate-amount');
    var errorBox = form.querySelector('[data-donate-error]');
    var submit = form.querySelector('[data-donate-submit]');
    var requestId = form.querySelector('[data-request-id]');
    var min = parseFloat(form.dataset.min);
    var max = parseFloat(form.dataset.max);

    // One id per attempt: repeating the same request returns the same Checkout, never a second one.
    function newRequestId() {
        var bytes = new Uint8Array(16);
        crypto.getRandomValues(bytes);
        requestId.value = Array.prototype.map.call(bytes, function (b) {
            return ('0' + b.toString(16)).slice(-2);
        }).join('');
    }
    newRequestId();

    function showError(message) {
        errorBox.textContent = message;
        errorBox.hidden = !message;
    }

    function highlight() {
        form.querySelectorAll('[data-preset]').forEach(function (button) {
            button.classList.toggle('is-active', button.dataset.preset === amount.value.trim());
        });
    }

    form.querySelectorAll('[data-preset]').forEach(function (button) {
        button.addEventListener('click', function () {
            amount.value = button.dataset.preset;
            showError('');
            highlight();
        });
    });
    amount.addEventListener('input', function () {
        showError('');
        highlight();
    });
    highlight();

    form.addEventListener('submit', async function (event) {
        event.preventDefault();

        var value = amount.value.trim().replace(/^\$/, '');
        var dollars = parseFloat(value);
        if (!/^\d{1,4}(\.\d{1,2})?$/.test(value) || dollars < min || dollars > max) {
            showError('Enter an amount from $' + min + ' to $' + max.toLocaleString('en-US') + ', like 10 or 12.50.');
            amount.focus();
            return;
        }

        submit.disabled = true;
        showError('');
        try {
            var data = await site.postJson(form.getAttribute('action'), {
                amount: value,
                frequency: form.querySelector('[name="frequency"]:checked').value,
                request_id: requestId.value
            });
            if (data && typeof data.url === 'string' && data.url.indexOf('https://checkout.stripe.com/') === 0) {
                window.location.assign(data.url);
                return;
            }
            showError((data && data.error) || 'Something went wrong. Please try again.');
            // A refused request id can't be reused; a network or Stripe hiccup can, so only reset after a real answer.
            newRequestId();
        } catch (err) {
            showError('Could not reach the site. Check your connection and try again.');
        }
        submit.disabled = false;
    });
})();
