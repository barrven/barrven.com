// Scale Randomizer, "Custom" tab: an etude written by AI from the set on screen (signed-in accounts only; the
// server checks that too). Loaded after builder.js, whose currentSet it reads, and randomizer.js, whose
// openEtude() shows it. POST /randomizer/etude sends back the etude as MusicXML for both clefs, already checked
// and rewritten by the server (Modules\Randomizer\EtudeXml); if that answer is lost, GET /randomizer/etude/{id}
// collects it (see run()). The last etude is kept for this browser tab, and can be saved to the account
// (POST /randomizer/etudes, from the job the server kept): saved etudes are listed under the box.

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
      start(scales, since) {
        clearInterval(timer);
        wrap.classList.remove("finishing");
        expected = Math.min(80, 20 + 6 * scales);   // seconds: a rough guess from the size of the set
        started = since || Date.now();
        wrap.hidden = false;
        tick();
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

  // The account's saved etudes (newest first): {id, title, names, created_at}
  const savedBox = document.getElementById("cb-etude-saved");
  let saved = [];
  try {
    const list = savedBox ? JSON.parse(savedBox.dataset.etudes) : [];
    if (Array.isArray(list)) saved = list;
  } catch {
    // Unreadable: show none
  }

  // The box shows once there is a set to write about (or an etude to open again, or a saved one)
  function sync() {
    box.hidden = currentSet.length === 0 && last === null && saved.length === 0;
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

  // How varied the etude is (0 plain to 4 highly varied), remembered with the rest of the page's settings
  const VARIATION_KEY = "scale-randomizer-etude-variation";
  const variation = document.getElementById("cb-etude-variation");
  const variationOut = document.getElementById("cb-etude-variation-out");
  const variationLabels = (() => {
    try {
      return JSON.parse(variation.dataset.labels);
    } catch {
      return [];
    }
  })();
  function showVariation() {
    const label = variationLabels[Number(variation.value)] || variation.value;
    variationOut.textContent = label;
    variation.setAttribute("aria-valuetext", label);
  }
  try {
    const saved = store.getItem(VARIATION_KEY);
    if (saved !== null && /^[0-9]$/.test(saved) && Number(saved) <= Number(variation.max)) variation.value = saved;
  } catch {
    // Storage unavailable: start in the middle
  }
  showVariation();
  variation.addEventListener("input", showVariation);
  variation.addEventListener("change", () => {
    try {
      store.setItem(VARIATION_KEY, variation.value);
    } catch {
      // Storage unavailable: the choice lasts until the page is closed
    }
  });

  try {
    const saved = JSON.parse(sessionStorage.getItem(LAST_KEY));
    if (saved && typeof saved.bass === "string" && typeof saved.treble === "string" && Array.isArray(saved.sections)) last = saved;
  } catch {
    // Nothing kept, or storage unavailable
  }

  // Each etude is a job the page names. If the request's connection drops while the model writes (a phone
  // locking its screen or switching apps, Cloudflare's 100 s limit), the server still finishes and keeps the
  // result, and the page collects it with GET /randomizer/etude/{id}. The job in progress is remembered for the
  // tab, so a reload carries on waiting for it too.
  const PENDING_KEY = "scale-randomizer-etude-pending";
  const GIVE_UP = 5 * 60 * 1000;   // the server reports a job still pending after 4 minutes as failed

  function newId() {
    if (crypto.randomUUID) return crypto.randomUUID();
    return [...crypto.getRandomValues(new Uint8Array(16))].map((b) => b.toString(16).padStart(2, "0")).join("");
  }

  function remember(job) {
    try {
      if (job) sessionStorage.setItem(PENDING_KEY, JSON.stringify(job));
      else sessionStorage.removeItem(PENDING_KEY);
    } catch {
      // Storage unavailable: a reload won't pick the job up again
    }
  }

  const wait = (ms) => new Promise((resolve) => {
    setTimeout(resolve, ms);
  });

  // Resolves once the page is visible: a phone pauses background tabs, so polling waits for it to come back
  function visible() {
    if (document.visibilityState === "visible") return Promise.resolve();
    return new Promise((resolve) => {
      const on = () => {
        if (document.visibilityState !== "visible") return;
        document.removeEventListener("visibilitychange", on);
        resolve();
      };
      document.addEventListener("visibilitychange", on);
    });
  }

  // Asks for the job until it is done or failed. A 404 at first may only mean the request is still on its way.
  async function collect(job) {
    let missing = 0;
    while (Date.now() - job.started < GIVE_UP) {
      await wait(3000);
      await visible();
      if (job.settled) return null;
      try {
        const response = await site.fetch(`/randomizer/etude/${encodeURIComponent(job.id)}`);
        const state = await response.json();
        if (state.status !== "pending") return state;
      } catch (error) {
        if (error.status === 404 && ++missing >= 4) throw new Error("The connection was lost before the etude was started. Please try again.");
        if (error.status === 401) throw error;
        // Otherwise (offline for a moment, a server hiccup) keep asking
      }
    }
    throw new Error("The etude took too long to write. Please try again.");
  }

  // A dropped connection has no status; Cloudflare's timeouts and gateway errors (502, 504, 520-527) say nothing
  // about the job either. All of those mean: go and ask for it.
  const lostAnswer = (error) => !error.status || error.status === 502 || error.status === 504 || (error.status >= 520 && error.status <= 527);

  async function run(job, resume) {
    busy = true;
    make.setAttribute("aria-busy", "true");
    make.textContent = "Writing…";
    sync();
    say("");
    progress.start(job.scales.length, job.started);
    remember(job);
    let ok = false;
    try {
      let etude;
      if (resume) {
        etude = await collect(job);
      } else {
        // A phone can also leave the request hanging without failing it, so after 100 s ask for the job anyway
        const posted = site.postJson("/randomizer/etude", { id: job.id, scales: job.scales, variation: job.variation }).catch((error) => {
          if (!lostAnswer(error)) throw error;
          return collect(job);
        });
        const late = wait(100000).then(() => (job.settled ? null : collect(job)));
        etude = await Promise.race([posted, late]);
      }
      if (etude.status === "failed") throw Object.assign(new Error(etude.error || "The etude could not be written. Please try again."), { status: 500 });
      if (typeof etude.bass !== "string" || typeof etude.treble !== "string") throw new Error("The etude could not be read.");
      last = { bass: etude.bass, treble: etude.treble, sections: Array.isArray(etude.sections) ? etude.sections : [], job: job.id };
      try {
        sessionStorage.setItem(LAST_KEY, JSON.stringify(last));
      } catch {
        // Storage unavailable or full: the etude lasts until the page is closed
      }
      ok = true;
      progress.stop(true);
      openEtude(last);
    } catch (error) {
      say(error.message && error.message !== "Failed to fetch"
        ? error.message
        : "The connection was lost while the etude was being written. Please try again.", true);
    } finally {
      job.settled = true;
      remember(null);
      if (!ok) progress.stop(false);
      busy = false;
      make.removeAttribute("aria-busy");
      make.textContent = "Write an etude";
      sync();
    }
  }

  make.addEventListener("click", () => {
    if (busy || currentSet.length === 0) return;
    if (currentSet.length > MAX_SCALES) {
      say(`An etude can use up to ${MAX_SCALES} scales. Make a set of ${MAX_SCALES} or fewer.`, true);
      return;
    }
    foldSettings(true);
    run({ id: newId(), scales: currentSet, variation: Number(variation.value), started: Date.now() }, false);
  });

  reopen.addEventListener("click", () => {
    if (last) openEtude(last);
  });

  // --- Saved etudes ---

  const savedList = document.getElementById("cb-etude-saved-list");
  const saveButton = document.getElementById("etude-save");
  const saveStatus = document.getElementById("etude-save-status");
  const dateFormat = new Intl.DateTimeFormat(undefined, { year: "numeric", month: "short", day: "numeric" });

  function sayInWindow(text, failed) {
    saveStatus.textContent = text;
    saveStatus.classList.toggle("failed", failed === true);
  }

  function keepLast() {
    try {
      sessionStorage.setItem(LAST_KEY, JSON.stringify(last));
    } catch {
      // Storage unavailable or full
    }
  }

  // The Save button follows the etude in the window: saved already, or never savable (no job to save it from)
  function syncSave() {
    const etude = shownEtude;
    if (!etude) return;
    const isSaved = typeof etude.saved === "number" && saved.some((item) => item.id === etude.saved);
    saveButton.hidden = !isSaved && typeof etude.job !== "string";
    saveButton.disabled = isSaved;
    saveButton.textContent = isSaved ? "Saved to your etudes" : "Save to my etudes";
  }

  document.addEventListener("randomizer:etude-shown", () => {
    sayInWindow("");
    syncSave();
  });

  function renderSaved() {
    savedBox.hidden = saved.length === 0;
    savedList.textContent = "";
    saved.forEach((item) => {
      const li = document.createElement("li");
      const open = document.createElement("button");
      open.type = "button";
      open.className = "etude-saved-open";
      open.textContent = item.title;
      const date = document.createElement("span");
      date.className = "etude-saved-date";
      date.textContent = dateFormat.format(new Date(item.created_at * 1000));
      const remove = document.createElement("button");
      remove.type = "button";
      remove.className = "link-btn etude-saved-delete";
      remove.textContent = "Delete";
      remove.setAttribute("aria-label", `Delete ${item.title}`);
      open.addEventListener("click", () => openSaved(item, open));
      remove.addEventListener("click", () => deleteSaved(item, remove));
      li.append(open, date, remove);
      savedList.appendChild(li);
    });
    sync();
  }

  async function openSaved(item, button) {
    if (button.getAttribute("aria-busy") === "true") return;
    button.setAttribute("aria-busy", "true");
    try {
      const response = await site.fetch(`/randomizer/etudes/${encodeURIComponent(item.id)}`);
      const etude = await response.json();
      if (typeof etude.bass !== "string" || typeof etude.treble !== "string") throw new Error("This etude could not be read.");
      openEtude({ title: etude.title, sections: Array.isArray(etude.sections) ? etude.sections : [], bass: etude.bass, treble: etude.treble, saved: item.id });
      say("");
    } catch (error) {
      say(error.message && error.message !== "Failed to fetch" ? error.message : "Couldn't open that etude just now. Please try again.", true);
    } finally {
      button.removeAttribute("aria-busy");
    }
  }

  async function deleteSaved(item, button) {
    if (!confirm(`Delete "${item.title}"? This can't be undone.`)) return;
    button.disabled = true;
    try {
      await site.postJson(`/randomizer/etudes/${encodeURIComponent(item.id)}/delete`, {});
      saved = saved.filter((other) => other.id !== item.id);
      say("");
    } catch (error) {
      if (error.status === 404) {
        saved = saved.filter((other) => other.id !== item.id);
      } else {
        say(error.message && error.message !== "Failed to fetch" ? error.message : "Couldn't delete that etude just now. Please try again.", true);
        button.disabled = false;
        return;
      }
    }
    renderSaved();
    syncSave();
  }

  saveButton.addEventListener("click", async () => {
    const etude = shownEtude;
    if (!etude || typeof etude.job !== "string" || saveButton.disabled) return;
    saveButton.disabled = true;
    saveButton.textContent = "Saving…";
    sayInWindow("");
    try {
      const item = await site.postJson("/randomizer/etudes", { job: etude.job });
      saved = [item, ...saved.filter((other) => other.id !== item.id)];
      etude.saved = item.id;
      if (last && last.job === etude.job) {
        last.saved = item.id;
        keepLast();
      }
      renderSaved();
      sayInWindow("Saved. It is listed under “Your saved etudes” on the Custom tab.");
    } catch (error) {
      sayInWindow(error.message && error.message !== "Failed to fetch" ? error.message : "Couldn't save the etude just now. Please try again.", true);
    } finally {
      syncSave();
    }
  });

  renderSaved();

  sync();

  // A job this tab was waiting for when it was reloaded (or killed in the background)
  try {
    const pending = JSON.parse(sessionStorage.getItem(PENDING_KEY));
    if (pending && typeof pending.id === "string" && Array.isArray(pending.scales) && Date.now() - pending.started < GIVE_UP) {
      run(pending, true);
    } else {
      remember(null);
    }
  } catch {
    // Nothing pending
  }
})();
