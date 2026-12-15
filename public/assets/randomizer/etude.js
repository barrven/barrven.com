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

  // The progress bar while an etude is written. The server answers in one go, so the bar is an estimate: it
  // fills over the time an etude of this size usually takes, then creeps on (never quite reaching the end)
  // until the answer comes, when it jumps to full.
  const progress = (() => {
    const wrap = document.getElementById("cb-etude-progress");
    const bar = document.getElementById("cb-etude-progress-bar");
    const fill = document.getElementById("cb-etude-progress-fill");
    const label = document.getElementById("cb-etude-progress-text");
    const time = document.getElementById("cb-etude-progress-time");
    let timer = null;
    let started = 0;
    let expected = 0;

    function show(percent, text) {
      fill.style.width = `${percent}%`;
      bar.setAttribute("aria-valuenow", String(Math.round(percent)));
      bar.setAttribute("aria-valuetext", text);
      label.textContent = text;
    }

    function tick() {
      const seconds = (Date.now() - started) / 1000;
      const share = seconds / expected;
      let percent;
      let text;
      if (share < 1) {
        percent = 90 * share;
        text = share < 0.15 ? "Reading your set…" : share < 0.55 ? "Composing the etude…" : share < 0.85 ? "Writing out the notes…" : "Checking the music…";
      } else {
        percent = 90 + 8 * (1 - Math.exp(-(seconds - expected) / 20));
        text = "Taking a little longer than usual…";
      }
      show(percent, text);
      time.textContent = `${Math.floor(seconds)} s`;
    }

    return {
      start(scales) {
        clearInterval(timer);
        wrap.classList.remove("finishing");
        expected = Math.min(80, 20 + 6 * scales);   // seconds: a rough guess from the size of the set
        started = Date.now();
        wrap.hidden = false;
        show(0, "Reading your set…");
        time.textContent = "0 s";
        timer = setInterval(tick, 500);
      },
      // Fills the bar and hides it a moment later; after a failure it hides at once
      stop(ok) {
        clearInterval(timer);
        timer = null;
        if (!ok) {
          wrap.hidden = true;
          return;
        }
        wrap.classList.add("finishing");
        show(100, "Done");
        setTimeout(() => {
          if (timer === null) wrap.hidden = true;
        }, 600);
      },
    };
  })();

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
    say("");
    progress.start(currentSet.length);
    let ok = false;
    try {
      const etude = await site.postJson("/randomizer/etude", { scales: currentSet });
      if (typeof etude.bass !== "string" || typeof etude.treble !== "string") throw new Error("The etude could not be read.");
      last = { bass: etude.bass, treble: etude.treble, sections: Array.isArray(etude.sections) ? etude.sections : [] };
      try {
        sessionStorage.setItem(LAST_KEY, JSON.stringify(last));
      } catch {
        // Storage unavailable or full: the etude lasts until the page is closed
      }
      ok = true;
      progress.stop(true);
      openEtude(last);
    } catch (error) {
      // No status means no answer reached the page at all (the connection dropped): say so in words
      say(error.status
        ? error.message || "The etude could not be written. Please try again."
        : "The connection was lost while the etude was being written. Please try again.", true);
    } finally {
      if (!ok) progress.stop(false);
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
