// Cookie banner (src/templates/consent-banner.php). Posts the choice to
// /consent, which sets the cookies on the server, and hides the banner.
// Without JavaScript the banner is an ordinary form that does the same.
// "Cookie settings" in the footer shows the banner again to change the answer.
(function () {
    'use strict';

    var banner = document.querySelector('[data-consent-banner]');
    if (!banner) return;
    var form = banner.querySelector('[data-consent-form]');

    form.addEventListener('submit', function (event) {
        var choice = event.submitter && event.submitter.value;
        if (!choice || !window.fetch) return; // let the form post normally

        event.preventDefault();
        var data = new FormData(form);
        data.set('choice', choice);
        banner.hidden = true;
        fetch(form.action, {
            method: 'POST',
            body: data,
            headers: { 'Accept': 'application/json' },
            credentials: 'same-origin'
        }).then(function (response) {
            if (!response.ok) throw new Error('HTTP ' + response.status);
            document.dispatchEvent(new CustomEvent('barrven:consent', { detail: { granted: choice === 'granted' } }));
        }).catch(function () {
            banner.hidden = false; // try again, or fall back to posting the form
        });
    });

    document.querySelectorAll('[data-consent-open]').forEach(function (button) {
        button.addEventListener('click', function () {
            banner.hidden = false;
            var first = banner.querySelector('button');
            if (first) first.focus();
        });
    });
})();
