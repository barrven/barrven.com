// Scale Randomizer: the "Send feedback" dialog. Sends to POST /randomizer/feedback, which files it in the
// site's feedback inbox. Along with the message it sends only which tab was open and the clef choice, and
// the Cloudflare Turnstile token. The token handling follows core/contact.js.
(function () {
  const overlay = document.getElementById("feedbackDialog");
  const form = document.getElementById("feedbackForm");
  if (!overlay || !form) return;

  const errorEl = form.querySelector("[data-form-error]");
  const successEl = form.querySelector("[data-form-success]");
  const submitBtn = form.querySelector('button[type="submit"]');
  const captchaEl = document.getElementById("feedbackCaptcha");
  let token = ""; // the widget's current, unsent token
  let stale = false; // a token was used: get a new one when it's next needed
  let submitting = false;

  function showError(message) {
    errorEl.textContent = message;
    errorEl.hidden = false;
  }

  // Turnstile is loaded only when the dialog is first opened (site.turnstile loads it once per page)
  function loadCaptcha() {
    if (!captchaEl.dataset.sitekey) return;
    site.turnstile
      .render(captchaEl, {
        sitekey: captchaEl.dataset.sitekey,
        callback: (t) => {
          token = t;
          stale = false;
        },
        "expired-callback": () => {
          token = "";
        },
        "error-callback": () => {
          token = "";
        },
      })
      .catch(() => {
        // Offline or blocked: the next open tries again
      });
  }

  // A token is single-use: ask for a new one only when the visitor is about to need it
  function refreshCaptcha() {
    if (!stale) return;
    stale = false;
    token = "";
    site.turnstile.reset(captchaEl);
  }

  // The server has verified (and so used up) this token
  function used(sent) {
    if (token !== sent) return; // the widget has already replaced it
    token = "";
    stale = true;
  }

  document.addEventListener("click", (event) => {
    if (!event.target.closest("[data-feedback-open]")) return;
    errorEl.hidden = true;
    successEl.hidden = true;
    site.dialog.open(overlay);
    loadCaptcha();
    refreshCaptcha();
  });

  // Typing again after a send clears the "thanks" so it isn't mistaken for the next message
  form.addEventListener("input", () => {
    successEl.hidden = true;
    refreshCaptcha();
  });

  form.addEventListener("submit", async (event) => {
    event.preventDefault();
    if (submitting) return; // one request at a time: never send a token twice
    errorEl.hidden = true;
    successEl.hidden = true;

    if (!token) {
      showError('Please complete the "I\'m not a robot" check.');
      return;
    }

    const sent = token;
    const data = {};
    new FormData(form).forEach((value, key) => {
      data[key] = value;
    });
    const tab = document.querySelector(".randomizer .tab[aria-selected='true']");
    data.screen = tab ? tab.textContent.trim() : "";
    data.clef = document.getElementById("clef")?.value || "";
    data.turnstile = sent;

    submitting = true;
    submitBtn.disabled = true;
    try {
      await site.postJson(form.dataset.url, data);
      form.reset();
      successEl.hidden = false;
      used(sent);
    } catch (err) {
      showError(err.message);
      // A refusal before the robot check leaves the token unused, so the visitor can fix the form and resend
      // without another check. Otherwise it may have been used: get a new one now.
      if (!(err.data && err.data.captcha === "unused")) {
        used(sent);
        refreshCaptcha();
      }
    } finally {
      submitting = false;
      submitBtn.disabled = false;
    }
  });
})();
