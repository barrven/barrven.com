(function () {
    var overlay = document.getElementById('contactDialog');
    var form = document.getElementById('contactForm');
    var openBtn = document.getElementById('contactOpen');
    if (!overlay || !form || !openBtn) return;

    var errorEl = form.querySelector('[data-form-error]');
    var successEl = form.querySelector('[data-form-success]');
    var submitBtn = form.querySelector('button[type="submit"]');

    openBtn.addEventListener('click', function () {
        errorEl.hidden = true;
        successEl.hidden = true;
        site.dialog.open(overlay);
    });

    form.addEventListener('submit', async function (event) {
        event.preventDefault();
        errorEl.hidden = true;
        successEl.hidden = true;
        submitBtn.disabled = true;

        var data = {};
        new FormData(form).forEach(function (value, key) { data[key] = value; });

        try {
            await site.postJson(form.dataset.url, data);
            form.reset();
            successEl.hidden = false;
        } catch (err) {
            errorEl.textContent = err.message;
            errorEl.hidden = false;
        } finally {
            submitBtn.disabled = false;
        }
    });
})();
