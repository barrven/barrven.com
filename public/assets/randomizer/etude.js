// Scale Randomizer, "Custom" tab: an etude written by AI from the set on screen (signed-in accounts only; the
// server checks that too). Loaded after builder.js, whose currentSet it reads, and randomizer.js, whose
// openEtude() shows it. POST /randomizer/etude sends back the etude as MusicXML for both clefs, already checked
// and rewritten by the server (Modules\Randomizer\EtudeXml); the last one is kept for this browser tab.

(() => {
  const box = document.getElementById("cb-etude");
  const make = document.getElementById("cb-etude-make");
  const reopen = document.getElementById("cb-etude-open");
  const status = document.getElementById("cb-etude-status");
  const LAST_KEY = "scale-randomizer-etude";
  const MAX_SCALES = 12;
  let last = null;
  let busy = false;

  function say(text, failed) {
    if (!status) return;
    status.textContent = text;
    status.classList.toggle("failed", failed === true);
  }

  // The box shows once there is a set to write about (or an etude to open again)
  function sync() {
    box.hidden = currentSet.length === 0 && last === null;
    if (!make) return;
    make.disabled = busy || currentSet.length === 0;
    if (reopen) reopen.hidden = last === null;
  }

  // Keeps the button's state in step with the set (builder.js shows new sets through renderBuilder)
  new MutationObserver(sync).observe(document.getElementById("cb-results"), { childList: true });

  if (!make) {
    sync();
    return;   // signed out: the box only says to sign in
  }

  try {
    const saved = JSON.parse(sessionStorage.getItem(LAST_KEY));
    if (saved && typeof saved.bass === "string" && typeof saved.treble === "string" && Array.isArray(saved.sections)) last = saved;
  } catch {
    // Nothing kept, or storage unavailable
  }

  make.addEventListener("click", async () => {
    if (busy || currentSet.length === 0) return;
    if (currentSet.length > MAX_SCALES) {
      say(`An etude can use up to ${MAX_SCALES} scales. Make a set of ${MAX_SCALES} or fewer.`, true);
      return;
    }
    busy = true;
    make.setAttribute("aria-busy", "true");
    make.textContent = "Writing…";
    sync();
    say("Writing your etude. This can take up to a minute.");
    try {
      const etude = await site.postJson("/randomizer/etude", { scales: currentSet });
      if (typeof etude.bass !== "string" || typeof etude.treble !== "string") throw new Error("The etude could not be read.");
      last = { bass: etude.bass, treble: etude.treble, sections: Array.isArray(etude.sections) ? etude.sections : [] };
      try {
        sessionStorage.setItem(LAST_KEY, JSON.stringify(last));
      } catch {
        // Storage unavailable or full: the etude lasts until the page is closed
      }
      say("");
      openEtude(last);
    } catch (error) {
      say(error.message || "The etude could not be written. Please try again.", true);
    } finally {
      busy = false;
      make.removeAttribute("aria-busy");
      make.textContent = "Write an etude";
      sync();
    }
  });

  reopen.addEventListener("click", () => {
    if (last) openEtude(last);
  });

  sync();
})();
