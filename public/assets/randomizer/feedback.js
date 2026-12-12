// Scale Randomizer: the "Send feedback" dialog. Sends to POST /randomizer/feedback, which files it in the
// site's feedback inbox. Along with the message it sends only which tab was open and the clef choice.
(function () {
  const overlay = document.getElementById("feedbackDialog");
  const form = document.getElementById("feedbackForm");
  if (!overlay || !form) return;

  const errorEl = form.querySelector("[data-form-error]");
  const successEl = form.querySelector("[data-form-success]");
  const submitBtn = form.querySelector('button[type="submit"]');
  let submitting = false;

  document.addEventListener("click", (event) => {
    if (!event.target.closest("[data-feedback-open]")) return;
    errorEl.hidden = true;
    successEl.hidden = true;
    site.dialog.open(overlay);
  });

  // Typing again after a send clears the "thanks" so it isn't mistaken for the next message
  form.addEventListener("input", () => {
    successEl.hidden = true;
  });

  form.addEventListener("submit", async (event) => {
    event.preventDefault();
    if (submitting) return;
    errorEl.hidden = true;
    successEl.hidden = true;

    const data = {};
    new FormData(form).forEach((value, key) => {
      data[key] = value;
    });
    const tab = document.querySelector(".randomizer .tab[aria-selected='true']");
    data.screen = tab ? tab.textContent.trim() : "";
    data.clef = document.getElementById("clef")?.value || "";

    submitting = true;
    submitBtn.disabled = true;
    try {
      await site.postJson(form.dataset.url, data);
      form.reset();
      successEl.hidden = false;
    } catch (err) {
      errorEl.textContent = err.message;
      errorEl.hidden = false;
    } finally {
      submitting = false;
      submitBtn.disabled = false;
    }
  });
})();
