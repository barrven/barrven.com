// Renders the Cloudflare Turnstile widget on the tier list sign-in forms.
// Rendered inside the form, Turnstile adds its token as "cf-turnstile-response".
(function () {
    'use strict';

    var boxes = Array.prototype.slice.call(document.querySelectorAll('[data-turnstile]'))
        .filter(function (box) { return box.dataset.sitekey; });
    if (!boxes.length) return;

    window.onTurnstileLoad = function () {
        boxes.forEach(function (box) {
            turnstile.render(box, { sitekey: box.dataset.sitekey });
        });
    };

    var script = document.createElement('script');
    script.src = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit&onload=onTurnstileLoad';
    script.async = true;
    document.head.appendChild(script);
})();
