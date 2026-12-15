// Scale Randomizer. Loaded deferred, so the DOM is ready when this runs.
// Sheet music comes from /randomizer/mxml/<file> (see modules/randomizer).

const COUNT = 4;
const lists = {
  keys: [
    "A minor",
    "E minor",
    "B minor",
    "F♯ minor",
    "C♯ minor",
    "G♯ minor",
    "A♭ minor",
    "E♭ minor",
    "A♯ minor",
    "B♭ minor",
    "D minor",
    "G minor",
    "C minor",
    "F minor",
    "D♯ minor",
    "C major",
    "G major",
    "D major",
    "A major",
    "E major",
    "B major",
    "F♯ major",
    "C♯ major",
    "F major",
    "B♭ major",
    "E♭ major",
    "A♭ major",
    "D♭ major",
    "G♭ major",
    "C♭ major",
  ],
  articulations: [
    "All slurred",
    "All tongued",
    "2 slurred, 2 tongued",
    "2 tongued, 2 slurred",
    "2 slurred, 2 slurred",
    "3 slurred, 1 tongued",
    "1 tongued, 3 slurred",
    "1 tongued, 2 slurred, 1 tongued",
  ],
  arpeggios: [
    "Arpeggio",
    "Dominant 7th",
    "Diminished 7th",
  ],
  minorForms: [
    "Harmonic",
    "Melodic",
  ],
};

function pick(list) {
  return list[Math.floor(Math.random() * list.length)];
}

// Fisher-Yates shuffle, then take the first n: guarantees unique keys
function sample(list, n) {
  const copy = [...list];
  for (let i = copy.length - 1; i > 0; i--) {
    const j = Math.floor(Math.random() * (i + 1));
    [copy[i], copy[j]] = [copy[j], copy[i]];
  }
  return copy.slice(0, n);
}

// Everything the page remembers goes through `store`, which has the same getItem/setItem/removeItem as localStorage
// (the fallback, always kept up to date). For a signed-in account the page also carries the account's saved copy
// (data-state): that wins, and anything only this browser has is uploaded to the account. Changes are saved to the
// account a moment after they are made (POST /randomizer/state).
const store = (() => {
  const root = document.querySelector(".randomizer");
  const account = root.dataset.account === "1";
  const KEYS = [
    "scale-randomizer-progress", "scale-randomizer-problems", "scale-randomizer-clef", "scale-randomizer-tab",
    "scale-randomizer-builder", "scale-randomizer-builder-set", "scale-randomizer-presets",
    "scale-randomizer-tempo", "scale-randomizer-player-options", "scale-randomizer-etude-variation",
    "scale-randomizer-sheet-zoom",
  ];
  const status = document.getElementById("sync-status");
  const accountNote = status.textContent.trim();
  let pending = {};
  let timer = null;
  let retry = null;

  function say(text, failed) {
    status.textContent = text;
    status.classList.toggle("failed", failed === true);
  }

  async function flush(leaving) {
    clearTimeout(timer);
    timer = null;
    if (!account || Object.keys(pending).length === 0) return;
    const changes = pending;
    pending = {};
    try {
      const response = await site.fetch("/randomizer/state", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ changes }),
        keepalive: leaving === true,
      });
      await response.json();
      say(accountNote);
    } catch {
      // Keep what could not be saved (newer changes win) and try again shortly
      pending = { ...changes, ...pending };
      say("Couldn't save to your account just now. It is kept on this device and will be tried again.", true);
      clearTimeout(retry);
      retry = setTimeout(flush, 15000);
    }
  }

  function queue(name, value) {
    if (!account) return;
    pending[name] = value;
    clearTimeout(timer);
    timer = setTimeout(flush, 800);
  }

  if (account) {
    let saved = {};
    try {
      saved = JSON.parse(root.dataset.state) || {};
    } catch {
      // Unreadable: treat the account as having nothing saved
    }
    KEYS.forEach((name) => {
      try {
        if (typeof saved[name] === "string") {
          localStorage.setItem(name, saved[name]);
        } else if (localStorage.getItem(name) !== null) {
          queue(name, localStorage.getItem(name));
        }
      } catch {
        // Storage unavailable: the account copy is still used for this visit below
      }
    });
    document.addEventListener("visibilitychange", () => {
      if (document.visibilityState === "hidden") flush(true);
    });
    // Signing out: save what is pending, then forget the account's settings on this device
    document.addEventListener("submit", (event) => {
      if (!event.target.matches?.('form[action$="/account/logout"]')) return;
      flush(true);
      KEYS.forEach((name) => {
        try {
          localStorage.removeItem(name);
        } catch {
          // Nothing to clear
        }
      });
    });
    // Without localStorage the account's copy still has to answer getItem
    const memory = { ...saved };
    return {
      getItem(name) {
        try {
          const value = localStorage.getItem(name);
          return value !== null ? value : (memory[name] ?? null);
        } catch {
          return memory[name] ?? null;
        }
      },
      setItem(name, value) {
        memory[name] = value;
        queue(name, value);
        localStorage.setItem(name, value);
      },
      removeItem(name) {
        delete memory[name];
        queue(name, null);
        localStorage.removeItem(name);
      },
    };
  }

  return localStorage;
})();

// Progress is tracked per pitch, so enharmonic spellings (F♯ / G♭) share one entry
const STORAGE_KEY = "scale-randomizer-progress";
const NOTE_VALUES = { C: 0, D: 2, E: 4, F: 5, G: 7, A: 9, B: 11 };

function pitchClass(key) {
  const [note] = key.split(" ");
  let value = NOTE_VALUES[note[0]];
  if (note.includes("♯")) value += 1;
  if (note.includes("♭")) value -= 1;
  return (value + 12) % 12;
}

function progressId(key, form) {
  const quality = key.endsWith("minor") ? "minor" : "major";
  return form ? `${pitchClass(key)} ${quality} ${form}` : `${pitchClass(key)} ${quality}`;
}

const allIds = new Set();
lists.keys.forEach(key => {
  if (key.endsWith("minor")) {
    lists.minorForms.forEach(form => allIds.add(progressId(key, form)));
  } else {
    allIds.add(progressId(key));
  }
});

function loadCompleted() {
  try {
    const saved = JSON.parse(store.getItem(STORAGE_KEY)) || [];
    return new Set(saved.filter(id => allIds.has(id)));
  } catch {
    return new Set();
  }
}

function saveCompleted() {
  try {
    store.setItem(STORAGE_KEY, JSON.stringify([...completed]));
  } catch {
    // Storage unavailable: progress lasts until the page is closed
  }
}

const completed = loadCompleted();

// Scales the player has flagged as needing extra work; filterable via the "Problem" option
const PROBLEM_STORAGE_KEY = "scale-randomizer-problems";

function loadProblems() {
  try {
    const saved = JSON.parse(store.getItem(PROBLEM_STORAGE_KEY)) || [];
    return new Set(saved.filter(id => allIds.has(id)));
  } catch {
    return new Set();
  }
}

function saveProblems() {
  try {
    store.setItem(PROBLEM_STORAGE_KEY, JSON.stringify([...problems]));
  } catch {
    // Storage unavailable: flags last until the page is closed
  }
}

const problems = loadProblems();

let currentFilter = "all";

function updateProgress() {
  const done = completed.size;
  const total = allIds.size;
  document.getElementById("progress-text").textContent = `${done} / ${total} completed`;
  document.getElementById("progress-fill").style.width = `${(done / total) * 100}%`;
}

function setDoneState(li, id) {
  const isDone = completed.has(id);
  li.classList.toggle("done", isDone);
  li.querySelector(".done-toggle").textContent = isDone ? "Done ✓" : "Mark done";
}

function setProblemState(li, id) {
  const isProblem = problems.has(id);
  li.classList.toggle("problem", isProblem);
  li.querySelector(".problem-toggle").textContent = isProblem ? "Flagged 🚩" : "Flag as problem";
}

// Maps a card's key/form/articulation/arpeggio onto the corresponding
// MusicXML file names under data/mxml (served through this same page
// via the ?mxml= endpoint, since data/ sits outside the web root).
function keySlug(key) {
  const [note] = key.split(" ");
  const letter = note[0];
  if (note.includes("♯")) return `${letter}-sharp`;
  if (note.includes("♭")) return `${letter}-flat`;
  return letter;
}

function articulationSlug(articulation) {
  return articulation.replace(/,\s*/g, "-").replace(/\s+/g, "-");
}

// The treble clef (B♭ trumpet) copies of the files are named <file>-treble.musicxml (see bin/make-treble.php)
const CLEF_KEY = "scale-randomizer-clef";
let currentClef = "bass";
try {
  if (store.getItem(CLEF_KEY) === "treble") currentClef = "treble";
} catch {
  // Storage unavailable: start with the bass clef
}

function withClef(fileName) {
  return currentClef === "treble" ? fileName.replace(/\.musicxml$/, "-treble.musicxml") : fileName;
}

function scaleFileName(key, form, articulation) {
  const slug = keySlug(key);
  if (key.endsWith("minor")) {
    return `${slug}-minor-${form.toLowerCase()}-${articulationSlug(articulation)}.musicxml`;
  }
  return `${slug}-major-${articulationSlug(articulation)}.musicxml`;
}

// Natural-letter order used to count scale degrees up from the tonic
const SCALE_LETTERS = ["C", "D", "E", "F", "G", "A", "B"];
const PITCH_CLASS_SLUGS = ["C", "C-sharp", "D", "D-sharp", "E", "F", "F-sharp", "G", "G-sharp", "A", "A-sharp", "B"];

// Finds the correctly-spelled note `letterSteps` diatonic degrees above the
// tonic (e.g. 4 steps = a 5th, 6 steps = a 7th) and `semitoneInterval`
// semitones above it, falling back to a plain enharmonic spelling for
// notes with no single-accidental file (B♯, E♯, F♭, or a double accidental)
function degreeNoteSlug(tonicLetter, tonicPitchClass, letterSteps, semitoneInterval) {
  const tonicLetterIndex = SCALE_LETTERS.indexOf(tonicLetter);
  const degreeLetter = SCALE_LETTERS[(tonicLetterIndex + letterSteps) % 7];
  const naturalPitchClass = NOTE_VALUES[degreeLetter];
  const targetPitchClass = ((tonicPitchClass + semitoneInterval) % 12 + 12) % 12;
  let diff = ((targetPitchClass - naturalPitchClass) % 12 + 12) % 12;
  if (diff > 6) diff -= 12;

  if (diff === 0) return degreeLetter;
  if (diff === 1) {
    if (degreeLetter === "B") return "C";
    if (degreeLetter === "E") return "F";
    return `${degreeLetter}-sharp`;
  }
  if (diff === -1) {
    if (degreeLetter === "F") return "E";
    return `${degreeLetter}-flat`;
  }
  return PITCH_CLASS_SLUGS[targetPitchClass];
}

// The dom7 arpeggio is rooted on the 5th scale degree (the dominant) and
// the dim7 arpeggio on the raised 7th (the leading tone) of the card's key
function arpeggioRootSlug(key, arpeggioType) {
  if (arpeggioType === "Arpeggio") return keySlug(key);
  const tonicLetter = key[0];
  const tonicPitchClass = pitchClass(key);
  return arpeggioType === "Dominant 7th"
    ? degreeNoteSlug(tonicLetter, tonicPitchClass, 4, 7)
    : degreeNoteSlug(tonicLetter, tonicPitchClass, 6, 11);
}

function arpeggioFileName(key, arpeggioType) {
  const slug = arpeggioRootSlug(key, arpeggioType);
  if (arpeggioType === "Dominant 7th") return `${slug}-dom7.musicxml`;
  if (arpeggioType === "Diminished 7th") return `${slug}-dim7.musicxml`;
  const quality = key.endsWith("minor") ? "minor" : "major";
  return `${slug}-${quality}-arpeggio.musicxml`;
}

// Restricts the key/form pool to whatever the filter dropdown currently selects
function filteredKeys() {
  if (currentFilter === "major") return lists.keys.filter(key => key.endsWith("major"));
  if (currentFilter === "harmonic minor" || currentFilter === "melodic minor") {
    return lists.keys.filter(key => key.endsWith("minor"));
  }
  return lists.keys;
}

function filteredForms(key) {
  const forms = key.endsWith("minor") ? lists.minorForms : [null];
  if (currentFilter === "harmonic minor") return forms.filter(form => form === "Harmonic");
  if (currentFilter === "melodic minor") return forms.filter(form => form === "Melodic");
  if (currentFilter === "problem") return forms.filter(form => problems.has(progressId(key, form)));
  return forms;
}

// Picks COUNT distinct keys, taking unfinished key/form combos first and
// topping up with finished ones once fewer than COUNT remain unfinished
function chooseSet() {
  const chosen = [];
  const usedKeys = new Set();
  const usedIds = new Set();

  function add(key, forms) {
    const options = forms.filter(form => !usedIds.has(progressId(key, form)));
    if (usedKeys.has(key) || options.length === 0) return;
    const form = pick(options);
    chosen.push({ key, form });
    usedKeys.add(key);
    usedIds.add(progressId(key, form));
  }

  const keys = filteredKeys();

  for (const key of sample(keys, keys.length)) {
    if (chosen.length === COUNT) break;
    add(key, filteredForms(key).filter(form => !completed.has(progressId(key, form))));
  }
  for (const key of sample(keys, keys.length)) {
    if (chosen.length === COUNT) break;
    add(key, filteredForms(key));
  }
  return sample(chosen, chosen.length);
}

// --- Sheet music modal ---

const modal = document.getElementById("sheet-modal");
const modalTitle = document.getElementById("modal-title");
const modalClose = document.getElementById("modal-close");
const scaleContainer = document.getElementById("osmd-scale");
const arpeggioContainer = document.getElementById("osmd-arpeggio");
const arpeggioHeading = document.getElementById("arpeggio-heading");
const arpeggioSection = document.getElementById("arpeggio-section");
const scaleHeading = document.getElementById("scale-heading");

function closeModal() {
  modal.hidden = true;
  document.querySelectorAll(".entry.expanded").forEach(el => el.classList.remove("expanded"));
}

modalClose.addEventListener("click", closeModal);
modal.addEventListener("click", (event) => {
  if (event.target === modal) closeModal();
});
document.addEventListener("keydown", (event) => {
  if (event.key === "Escape" && !modal.hidden) closeModal();
});

// The MusicXML text of each section's current file, so the player can read the notes from it
const sheetXml = new WeakMap();

// --- Size of the music ---
// The music is drawn at a zoom the reader picks: "fit" (the default) scales it to the window's width, but never
// below FIT.min, where the notes would get too small to read; past that OSMD puts fewer bars on each line
// instead. The other choices are fixed sizes. The choice is remembered with the page's other settings.
const ZOOM_KEY = "scale-randomizer-sheet-zoom";
const ZOOMS = [0.5, 0.6, 0.7, 0.8, 0.9, 1, 1.2, 1.4];
const FIT = { width: 1100, min: 0.6, max: 1 };   // fit: 1100 px of width draws at 100%, a phone at 60%
const zoomSelect = document.getElementById("sheet-zoom");
let zoomChoice = "fit";
try {
  const saved = store.getItem(ZOOM_KEY);
  if (saved !== null && ZOOMS.includes(Number(saved))) zoomChoice = saved;
} catch {
  // Storage unavailable: fit to width
}

// The drawn sheets (container -> OSMD), so a new size or window width redraws them without fetching again
const sheets = new Map();

function fitZoom(container) {
  const width = container.clientWidth;
  return Math.round(Math.min(FIT.max, Math.max(FIT.min, width / FIT.width)) * 100) / 100;
}

function zoomFor(container) {
  return zoomChoice === "fit" ? fitZoom(container) : Number(zoomChoice);
}

// Shows the choice in the menu; "Fit to width" also says the size it came to
function showZoom() {
  zoomSelect.value = zoomChoice;
  const fit = zoomSelect.querySelector('option[value="fit"]');
  fit.textContent = !modal.hidden && scaleContainer.clientWidth > 0
    ? `Fit to width (${Math.round(fitZoom(scaleContainer) * 100)}%)`
    : "Fit to width";
}

// OSMD's drawing options for the window. "compact" leaves out the space kept for titles and credits, and the
// part name ("Bass") is left out too.
function sheetOptions(options) {
  return {
    autoResize: false,
    drawTitle: false,
    drawPartNames: false,
    drawingParameters: "compact",
    ...options,
  };
}

// OSMD centres an etude's section label ("C major, all slurred") over the first note of its line, so a long one
// can start left of the page and be cut off. This moves any text that starts left of `left` (in the SVG's
// units) to start there. Also used by pdf.js.
function keepTextInside(root, left) {
  root.querySelectorAll("svg text").forEach((text) => {
    const x = Number(text.getAttribute("x"));
    if (Number.isFinite(x) && x < left) text.setAttribute("x", String(left));
  });
}

function draw(container, osmd) {
  osmd.zoom = zoomFor(container);
  osmd.render();
  keepTextInside(container, 4);
}

function redraw(container) {
  const osmd = sheets.get(container);
  if (!osmd || container.clientWidth === 0) return;
  try {
    draw(container, osmd);
  } catch {
    // Keep what is on screen
  }
}

function redrawAll() {
  sheets.forEach((osmd, container) => redraw(container));
  showZoom();
}

function setZoom(choice) {
  zoomChoice = choice;
  try {
    store.setItem(ZOOM_KEY, choice);
  } catch {
    // Storage unavailable: the choice lasts until the page is closed
  }
  redrawAll();
}

// Draws MusicXML text in a container and keeps the text for the player. Extra OSMD options can be given
// (the etude asks OSMD to beam its notes, as it carries no beams of its own).
async function renderXml(container, xml, options) {
  sheets.delete(container);
  sheetXml.set(container, xml);
  container.textContent = "";
  const osmd = new opensheetmusicdisplay.OpenSheetMusicDisplay(container, sheetOptions(options));
  await osmd.load(xml);
  draw(container, osmd);
  sheets.set(container, osmd);
  showZoom();
}

async function renderSheet(container, fileName) {
  container.textContent = "Loading…";
  sheetXml.delete(container);
  sheets.delete(container);
  try {
    const response = await fetch(`/randomizer/mxml/${encodeURIComponent(fileName)}`);
    if (!response.ok) throw new Error(`HTTP ${response.status}`);
    await renderXml(container, await response.text());
  } catch (err) {
    sheetXml.delete(container);
    sheets.delete(container);
    container.textContent = `Couldn't load ${fileName}.`;
  }
}

function slugToDisplayName(slug) {
  return slug.replace("-sharp", "♯").replace("-flat", "♭");
}

// Opens the sheet music window for one scale: a title, the scale's file and, optionally, an arpeggio's
// heading and file. Both files are the bass clef names; the clef choice is applied here.
function openSheets(li, title, scaleFile, arpeggio) {
  document.querySelectorAll(".entry.expanded").forEach(el => el.classList.remove("expanded"));
  li.classList.add("expanded");

  modalTitle.textContent = title + (currentClef === "treble" ? " (treble clef)" : "");
  scaleHeading.textContent = "Scale";
  // The custom layout can leave the arpeggio out; then only the scale is shown
  arpeggioSection.hidden = !arpeggio;
  if (arpeggio) arpeggioHeading.textContent = arpeggio.heading;
  if (!arpeggio) sheets.delete(arpeggioContainer);
  showEtudeTools(null);
  modal.hidden = false;

  renderSheet(scaleContainer, withClef(scaleFile));
  if (arpeggio) renderSheet(arpeggioContainer, withClef(arpeggio.file));
}

// The short name of each scale of an etude ("C major", "A harmonic minor", "D dorian"), from its section lines
// (see Modules\Randomizer\EtudePrompt: "<name> scale, articulation ..." or "<name> (jazz scale), ...")
function etudeNames(etude) {
  return (etude.sections || []).map((line) => String(line).split(/ scale,| \(jazz scale\)/)[0]);
}

function etudeTitle(etude) {
  if (typeof etude.title === "string" && etude.title !== "" && etude.title !== "Etude") return etude.title;
  const count = (etude.sections || []).length;
  return `Etude on ${count} ${count === 1 ? "scale" : "scales"}`;
}

// The etude open in the window (null for a scale): the PDF and Save buttons work on it (see etude.js)
let shownEtude = null;
const etudeTools = document.getElementById("etude-tools");

function showEtudeTools(etude) {
  shownEtude = etude;
  etudeTools.hidden = etude === null;
  document.dispatchEvent(new CustomEvent("randomizer:etude-shown", { detail: etude }));
}

// Opens the sheet music window for an etude (see etude.js): one score, in the clef chosen now
function openEtude(etude) {
  document.querySelectorAll(".entry.expanded").forEach(el => el.classList.remove("expanded"));
  const treble = currentClef === "treble";
  modalTitle.textContent = etudeTitle(etude) + (treble ? " (treble clef)" : "");
  scaleHeading.textContent = "Etude";
  arpeggioSection.hidden = true;
  sheets.delete(arpeggioContainer);
  showEtudeTools(etude);
  modal.hidden = false;
  scaleContainer.textContent = "Loading…";
  renderXml(scaleContainer, treble ? etude.treble : etude.bass, { autoBeam: true }).catch(() => {
    sheetXml.delete(scaleContainer);
    sheets.delete(scaleContainer);
    scaleContainer.textContent = "Couldn't show this etude. Try writing another one.";
  });
}

// The etude as a PDF to download, in the clef chosen now (see pdf.js)
const pdfButton = document.getElementById("etude-pdf");
pdfButton.addEventListener("click", async () => {
  if (!shownEtude || pdfButton.disabled) return;
  const etude = shownEtude;
  const treble = currentClef === "treble";
  const label = pdfButton.textContent;
  pdfButton.disabled = true;
  pdfButton.textContent = "Making the PDF…";
  try {
    await sheetPdf.download({
      xml: treble ? etude.treble : etude.bass,
      title: etudeTitle(etude) + (treble ? " (treble clef, B♭ trumpet)" : " (bass clef)"),
      subtitle: etudeNames(etude).join(" · "),
      fileName: `etude-${new Date().toISOString().slice(0, 10)}${treble ? "-treble" : ""}.pdf`,
      options: { autoBeam: true },
    });
    pdfButton.textContent = label;
  } catch {
    pdfButton.textContent = "Couldn't make the PDF";
    setTimeout(() => {
      pdfButton.textContent = label;
    }, 2500);
  } finally {
    pdfButton.disabled = false;
  }
});

// The size controls: the menu, and smaller / larger buttons that step through the fixed sizes (from "fit",
// they start at the size it came to)
function stepZoom(direction) {
  const now = zoomFor(scaleContainer.clientWidth > 0 ? scaleContainer : arpeggioContainer);
  const next = direction < 0
    ? [...ZOOMS].reverse().find((z) => z < now - 0.001)
    : ZOOMS.find((z) => z > now + 0.001);
  if (next !== undefined) setZoom(String(next));
}

zoomSelect.addEventListener("change", () => setZoom(zoomSelect.value));
document.getElementById("zoom-out").addEventListener("click", () => stepZoom(-1));
document.getElementById("zoom-in").addEventListener("click", () => stepZoom(1));
showZoom();

// A new window width reflows the music (and, fitting to width, resizes it). Only width changes count: drawing
// the music changes the height.
(() => {
  let width = 0;
  let timer = null;
  new ResizeObserver((entries) => {
    const now = Math.round(entries[0].contentRect.width);
    if (now === width || now === 0) return;
    const first = width === 0;
    width = now;
    if (first) return;
    clearTimeout(timer);
    timer = setTimeout(redrawAll, 150);
  }).observe(document.querySelector("#sheet-modal .modal-body"));
})();

function openSheetMusic(li, key, form, articulation, arpeggioType) {
  openSheets(
    li,
    form ? `${key} ${form} — ${articulation}` : `${key} — ${articulation}`,
    scaleFileName(key, form, articulation),
    arpeggioType && {
      heading: arpeggioType === "Arpeggio"
        ? arpeggioType
        : `${arpeggioType} (${slugToDisplayName(arpeggioRootSlug(key, arpeggioType))})`,
      file: arpeggioFileName(key, arpeggioType),
    },
  );
}

function render() {
  const results = document.getElementById("results");
  results.innerHTML = "";
  const set = chooseSet();

  if (set.length === 0) {
    const li = document.createElement("li");
    li.className = "empty-message";
    li.textContent = "No scales match this filter yet.";
    results.appendChild(li);
    return;
  }

  set.forEach(({ key, form }, i) => {
    const li = document.createElement("li");
    li.className = "entry";
    li.innerHTML = `
      <span class="num">${i + 1}</span>
      <div class="info">
        <span class="key"></span>
        <span class="detail minor-form"></span>
        <span class="detail articulation"></span>
        <span class="detail arpeggio"></span>
      </div>
      <div class="actions">
        <button class="done-toggle" type="button"></button>
        <button class="problem-toggle" type="button"></button>
      </div>
      <button class="sheet-toggle" type="button">View sheet music</button>`;
    li.querySelector(".key").textContent = key;
    const minorForm = li.querySelector(".minor-form");
    if (form) {
      minorForm.textContent = form;
    } else {
      // Keep an empty line (moved to the bottom) so major cards match the height of minor cards
      minorForm.textContent = " ";
      minorForm.setAttribute("aria-hidden", "true");
      minorForm.parentElement.appendChild(minorForm);
    }
    const articulation = pick(lists.articulations);
    const arpeggioType = pick(lists.arpeggios);
    li.querySelector(".articulation").textContent = articulation;
    li.querySelector(".arpeggio").textContent = arpeggioType;

    const id = progressId(key, form);
    setDoneState(li, id);
    li.querySelector(".done-toggle").addEventListener("click", () => {
      if (completed.has(id)) completed.delete(id);
      else completed.add(id);
      saveCompleted();
      setDoneState(li, id);
      updateProgress();
    });

    setProblemState(li, id);
    li.querySelector(".problem-toggle").addEventListener("click", () => {
      if (problems.has(id)) problems.delete(id);
      else problems.add(id);
      saveProblems();
      setProblemState(li, id);
      if (currentFilter === "problem") render();
    });

    li.querySelector(".sheet-toggle").addEventListener("click", () => {
      openSheetMusic(li, key, form, articulation, arpeggioType);
    });

    results.appendChild(li);
  });
}

const clefSelect = document.getElementById("clef");
clefSelect.value = currentClef;
clefSelect.addEventListener("change", () => {
  currentClef = clefSelect.value === "treble" ? "treble" : "bass";
  try {
    store.setItem(CLEF_KEY, currentClef);
  } catch {
    // Storage unavailable: the choice lasts until the page is closed
  }
});

document.getElementById("reset").addEventListener("click", () => {
  if (!confirm("Reset all progress?")) return;
  completed.clear();
  saveCompleted();
  updateProgress();
  render();
});

document.getElementById("filter").addEventListener("change", (event) => {
  currentFilter = event.target.value;
  render();
});

const button = document.getElementById("shuffle");
button.addEventListener("click", render);
updateProgress();
render();
