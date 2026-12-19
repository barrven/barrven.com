// Scale Randomizer, "Custom" tab: the player picks scale types, keys, articulations, arpeggios and
// how many scales, and gets a random set to match. Loaded after randomizer.js, whose helpers
// (lists, pick, sample, openSheetMusic) it shares.

// --- The set's window ---
// The set opens in a window of its own (above the sheet music window's place in the page, so a scale's
// sheet music opens on top of it). Closing it keeps the set: "Show the set" opens it again.

const setModal = document.getElementById("set-modal");
const showSetButton = document.getElementById("cb-show-set");

function openSetModal() {
  setModal.hidden = false;
  document.getElementById("set-modal-close").focus();
}

function closeSetModal() {
  if (setModal.hidden) return;
  setModal.hidden = true;
  if (!showSetButton.hidden) showSetButton.focus();
}

document.getElementById("set-modal-close").addEventListener("click", closeSetModal);
setModal.addEventListener("click", (event) => {
  if (event.target === setModal) closeSetModal();
});
// Escape closes the top window only: the sheet music window first when it is open over the set.
// This runs before randomizer.js's listener, which closes the sheet music window.
document.addEventListener("keydown", (event) => {
  if (event.key === "Escape" && !setModal.hidden && document.getElementById("sheet-modal").hidden) closeSetModal();
}, true);
showSetButton.addEventListener("click", openSetModal);

// --- Tabs ---

const TAB_KEY = "scale-randomizer-tab";
const tabs = [...document.querySelectorAll(".randomizer .tab")];

function showTab(tab) {
  tabs.forEach((t) => {
    const on = t === tab;
    t.setAttribute("aria-selected", on ? "true" : "false");
    t.tabIndex = on ? 0 : -1;
    document.getElementById(t.getAttribute("aria-controls")).hidden = !on;
  });
  closeModal();
  closeSetModal();
  try {
    store.setItem(TAB_KEY, tab.id);
  } catch {
    // Storage unavailable: the tab is not remembered
  }
}

tabs.forEach((tab, i) => {
  tab.addEventListener("click", () => showTab(tab));
  tab.addEventListener("keydown", (event) => {
    const step = event.key === "ArrowRight" ? 1 : event.key === "ArrowLeft" ? -1 : 0;
    if (!step) return;
    const next = tabs[(i + step + tabs.length) % tabs.length];
    showTab(next);
    next.focus();
    event.preventDefault();
  });
});

try {
  const saved = tabs.find((t) => t.id === store.getItem(TAB_KEY));
  if (saved) showTab(saved);
} catch {
  // Storage unavailable: start on the first tab
}

// --- Builder ---

const BUILDER_KEY = "scale-randomizer-builder";
const MAX_SCALES = 30;
const DEFAULTS = {
  types: ["major", "harmonic", "melodic"],
  keys: "all",
  note: "",
  articulations: [...lists.articulations],
  arpeggioMode: "some",
  arpeggios: ["Arpeggio"],
  count: 6,
};

// The jazz scale types and the way each root is spelled, written by bin/make-jazz.php
const JAZZ = (() => {
  try {
    return JSON.parse(document.querySelector(".randomizer").dataset.jazz).types || [];
  } catch {
    return [];
  }
})();
const jazzType = (id) => JAZZ.find((t) => t.id === id);

const builder = document.getElementById("builder");
const builderResults = document.getElementById("cb-results");
const builderNote = document.getElementById("cb-note");
const builderError = document.getElementById("cb-error");
const countInput = document.getElementById("cb-count");
const progressBox = document.getElementById("cb-progress");
const noteInput = document.getElementById("cb-note-name");
const noteHint = document.getElementById("cb-note-hint");

// The set on screen and which of its scales are done, kept so a reload doesn't lose it
const SET_KEY = "scale-randomizer-builder-set";
let currentSet = [];
const doneSet = new Set();

function saveSet() {
  try {
    store.setItem(SET_KEY, JSON.stringify({ set: currentSet, done: [...doneSet] }));
  } catch {
    // Storage unavailable: the set lasts until the page is closed
  }
}

function loadSet() {
  try {
    const saved = JSON.parse(store.getItem(SET_KEY));
    const ok = saved && Array.isArray(saved.set) && saved.set.every((item) => (item.jazz
      ? jazzType(item.jazz)?.roots.some((r) => r.slug === item.root) && typeof item.arpeggio === "boolean"
      : lists.keys.includes(item.key) && lists.articulations.includes(item.articulation)
        && (item.arpeggio === null || lists.arpeggios.includes(item.arpeggio))
        && (item.form === null || lists.minorForms.includes(item.form))));
    if (ok && saved.set.length > 0) return { set: saved.set, done: (saved.done || []).filter((i) => Number.isInteger(i) && i < saved.set.length) };
  } catch {
    // Unreadable: start without a set
  }
  return null;
}

function updateBuilderProgress() {
  progressBox.hidden = currentSet.length === 0;
  showSetButton.hidden = currentSet.length === 0;
  showSetButton.textContent = `Show the set (${doneSet.size} / ${currentSet.length} done)`;
  document.getElementById("set-modal-title").textContent = `Your set: ${currentSet.length} ${currentSet.length === 1 ? "scale" : "scales"}`;
  syncSettingsBar();
  document.getElementById("cb-progress-text").textContent = `${doneSet.size} / ${currentSet.length} completed`;
  document.getElementById("cb-progress-fill").style.width = `${currentSet.length ? (doneSet.size / currentSet.length) * 100 : 0}%`;
}

// The jazz scale types join the major and minor ones in the Scale types box (the select-all button stays last)
const typesBox = document.getElementById("cb-types");
const typesAll = document.getElementById("cb-types-all");
JAZZ.forEach((type) => {
  const label = document.createElement("label");
  const box = document.createElement("input");
  box.type = "checkbox";
  box.name = "types";
  box.value = `jazz:${type.id}`;
  label.append(box, ` ${type.label}`);
  typesBox.insertBefore(label, typesAll);
});

// The button says what it will do next: select all, or (when all are ticked) select none
function syncTypesButton() {
  const boxes = [...typesBox.querySelectorAll('input[type="checkbox"]')];
  typesAll.textContent = boxes.length > 0 && boxes.every((b) => b.checked) ? "Select none" : "Select all";
}

typesAll.addEventListener("click", () => {
  const boxes = [...typesBox.querySelectorAll('input[type="checkbox"]')];
  const all = boxes.every((b) => b.checked);
  boxes.forEach((b) => {
    b.checked = !all;
  });
  syncTypesButton();
});
typesBox.addEventListener("change", syncTypesButton);

// The articulation checkboxes come from the same list the CF Audition tab uses
const articulationBox = document.getElementById("cb-articulations");
lists.articulations.forEach((name) => {
  const label = document.createElement("label");
  const box = document.createElement("input");
  box.type = "checkbox";
  box.name = "articulations";
  box.value = name;
  label.append(box, ` ${name}`);
  articulationBox.appendChild(label);
});

function checked(name) {
  return [...builder.querySelectorAll(`input[name="${name}"]:checked`)].map((el) => el.value);
}

function readSettings() {
  return {
    types: checked("types"),
    keys: checked("keys")[0] || "all",
    note: noteInput.value.trim(),
    articulations: checked("articulations"),
    arpeggioMode: checked("arpeggioMode")[0] || "some",
    arpeggios: checked("arpeggios"),
    count: Number.parseInt(countInput.value, 10),
  };
}

function applySettings(s) {
  builder.querySelectorAll('input[type="checkbox"]').forEach((el) => {
    el.checked = (s[el.name] || []).includes(el.value);
  });
  builder.querySelectorAll('input[type="radio"]').forEach((el) => {
    el.checked = el.value === (el.name === "keys" ? s.keys : s.arpeggioMode);
  });
  syncArpeggioBoxes();
  syncTypesButton();
  noteInput.value = typeof s.note === "string" ? s.note : "";
  syncNoteHint();
  countInput.value = s.count;
}

function loadSettings() {
  try {
    const saved = JSON.parse(store.getItem(BUILDER_KEY));
    if (saved && typeof saved === "object") {
      const s = { ...DEFAULTS, ...saved };
      // An earlier version kept "none" among the arpeggio choices
      if (!saved.arpeggioMode && s.arpeggios.includes("none")) {
        s.arpeggios = s.arpeggios.filter((a) => a !== "none");
        s.arpeggioMode = s.arpeggios.length ? "some" : "none";
      }
      return s;
    }
  } catch {
    // Unreadable: use the defaults
  }
  return { ...DEFAULTS };
}

function saveSettings(s) {
  try {
    store.setItem(BUILDER_KEY, JSON.stringify(s));
  } catch {
    // Storage unavailable: the choices last until the page is closed
  }
}

// --- One key: a note name typed as C#, Db, c♯, B flat... ---

const LETTER_PC = { C: 0, D: 2, E: 4, F: 5, G: 7, A: 9, B: 11 };

// {name: "C♯", pc: 1}, or null when the text is not a note name
function parseNote(text) {
  const m = String(text || "").trim().match(/^([a-g])\s*(#|♯|b|♭|sharp|flat)?$/i);
  if (!m) return null;
  const acc = (m[2] || "").toLowerCase();
  const sign = acc === "#" || acc === "♯" || acc === "sharp" ? "♯" : acc === "" ? "" : "♭";
  const letter = m[1].toUpperCase();
  return { name: letter + sign, pc: (LETTER_PC[letter] + (sign === "♯" ? 1 : sign === "♭" ? -1 : 0) + 12) % 12 };
}

const tonicPc = (key) => parseNote(key.split(" ")[0]).pc;

// The major and minor key on that note, spelled as typed. A key that isn't written that way
// (D♯ major, D♭ minor) is played as the one that is (E♭ major, C♯ minor).
function keysForNote(note) {
  return ["major", "minor"].flatMap((mode) => {
    const same = lists.keys.filter((key) => key.endsWith(mode) && tonicPc(key) === note.pc);
    const exact = same.find((key) => key === `${note.name} ${mode}`);
    return exact ? [exact] : same;
  });
}

function syncNoteHint() {
  if (noteInput.value.trim() === "") {
    noteHint.textContent = "";
    return;
  }
  const note = parseNote(noteInput.value);
  noteHint.textContent = note
    ? `Plays ${keysForNote(note).join(" and ")}`
    : "Type a note from A to G, with # or b if needed.";
}

// Typing a note picks the One key option
noteInput.addEventListener("input", () => {
  const one = builder.querySelector('input[name="keys"][value="one"]');
  if (one) one.checked = true;
  syncNoteHint();
});

// Natural keys (A minor, C major) belong to both the sharp and the flat group
function keysFor(s) {
  const note = s.keys === "one" ? parseNote(s.note) : null;
  const allowed = note ? keysForNote(note) : lists.keys;
  return allowed.filter((key) => {
    const isMinor = key.endsWith("minor");
    if (isMinor && !s.types.some((t) => t === "harmonic" || t === "melodic")) return false;
    if (!isMinor && !s.types.includes("major")) return false;
    if (s.keys === "sharps") return !key.includes("♭");
    if (s.keys === "flats") return !key.includes("♯");
    return true;
  });
}

// The jazz scales that match the key choice: each selected type on each root (spelled the plainest way)
function jazzPool(s) {
  const pool = [];
  s.types.filter((t) => t.startsWith("jazz:")).forEach((t) => {
    const type = jazzType(t.slice(5));
    if (!type) return;
    const note = s.keys === "one" ? parseNote(s.note) : null;
    type.roots.forEach((root) => {
      if (note && root.pc !== note.pc) return;
      if (s.keys === "sharps" && root.name.includes("♭")) return;
      if (s.keys === "flats" && root.name.includes("♯")) return;
      pool.push({ jazz: type.id, root: root.slug });
    });
  });
  return pool;
}

const usesStandard = (s) => s.types.some((t) => !t.startsWith("jazz:"));

function problemWith(s) {
  if (s.types.length === 0) return "Choose at least one scale type.";
  if (s.keys === "one" && !parseNote(s.note)) return "Type the key's note name, such as C, F# or Bb.";
  if (usesStandard(s) && s.articulations.length === 0) return "Choose at least one articulation.";
  if (s.arpeggioMode === "some" && s.arpeggios.length === 0) return "Choose at least one arpeggio, or pick No arpeggios.";
  if (!Number.isInteger(s.count) || s.count < 1 || s.count > MAX_SCALES) {
    return `Number of scales must be between 1 and ${MAX_SCALES}.`;
  }
  return "";
}

const minorFormsFor = (s) => s.types.filter((t) => t === "harmonic" || t === "melodic").map((t) => (t === "harmonic" ? "Harmonic" : "Melodic"));

// Every scale that could be in the set: a key (with a minor form chosen when it is made) or a jazz
// scale on a root. With one key, each minor form counts as its own scale, so C gives C major,
// C harmonic minor and C melodic minor rather than two.
function pool(s) {
  const keys = keysFor(s).flatMap((key) => (s.keys === "one" && key.endsWith("minor")
    ? minorFormsFor(s).map((form) => ({ key, form }))
    : [{ key }]));
  return [...keys, ...jazzPool(s)];
}

function buildSet(s) {
  const minorForms = minorFormsFor(s);
  return sample(pool(s), s.count).map((entry) => {
    if (entry.jazz) {
      // A jazz scale's arpeggio is the 7th chord it is built on (not every scale has one)
      const chord = jazzType(entry.jazz).chord !== null && s.arpeggioMode === "some" && s.arpeggios.includes("Arpeggio");
      return { jazz: entry.jazz, root: entry.root, arpeggio: chord };
    }
    return {
      key: entry.key,
      form: entry.key.endsWith("minor") ? entry.form || pick(minorForms) : null,
      articulation: pick(s.articulations),
      arpeggio: s.arpeggioMode === "none" ? null : pick(s.arpeggios),
    };
  });
}

function renderBuilder(set) {
  builderResults.innerHTML = "";
  set.forEach((item, i) => {
    // What the card shows and what its sheet music window opens
    let key;
    let form;
    let articulation;
    let arpeggio;
    let open;
    if (item.jazz) {
      const type = jazzType(item.jazz);
      const root = type.roots.find((r) => r.slug === item.root);
      key = `${root.name} ${type.label}`;
      form = "Jazz scale";
      articulation = "One octave, up and down";
      arpeggio = item.arpeggio ? `${type.chord.label} arpeggio` : null;
      open = (li) => openSheets(li, key, `jazz-${type.id}-${root.slug}.musicxml`, arpeggio && {
        heading: `${arpeggio} (${root.name})`,
        file: `jazz-${type.id}-${root.slug}-chord.musicxml`,
      });
    } else {
      ({ key, form, articulation, arpeggio } = item);
      open = (li) => openSheetMusic(li, key, form, articulation, arpeggio);
    }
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
      <div class="actions"><button class="done-toggle" type="button"></button></div>
      <button class="sheet-toggle" type="button">View sheet music</button>`;
    li.querySelector(".key").textContent = key;
    li.querySelector(".minor-form").textContent = form || " ";
    if (!form) li.querySelector(".minor-form").setAttribute("aria-hidden", "true");
    li.querySelector(".articulation").textContent = articulation;
    const arpeggioLine = li.querySelector(".arpeggio");
    if (arpeggio) arpeggioLine.textContent = arpeggio;
    else arpeggioLine.remove();
    const toggle = li.querySelector(".done-toggle");
    const showDone = () => {
      const isDone = doneSet.has(i);
      li.classList.toggle("done", isDone);
      toggle.textContent = isDone ? "Done ✓" : "Mark done";
    };
    showDone();
    toggle.addEventListener("click", () => {
      if (doneSet.has(i)) doneSet.delete(i);
      else doneSet.add(i);
      showDone();
      saveSet();
      updateBuilderProgress();
    });
    li.querySelector(".sheet-toggle").addEventListener("click", () => open(li));
    builderResults.appendChild(li);
  });
  updateBuilderProgress();
}

// A new set starts with nothing done
function showSet(set, done) {
  currentSet = set;
  doneSet.clear();
  done.forEach((i) => doneSet.add(i));
  renderBuilder(set);
  saveSet();
}

document.getElementById("cb-reset").addEventListener("click", () => {
  if (!confirm("Clear the done marks on this set?")) return;
  doneSet.clear();
  renderBuilder(currentSet);
  saveSet();
});

// --- Settings, folded away once there is a set ---
// Making a set (or writing an etude) folds the choices (not the presets above them) into one line that says what they are;
// "Edit settings" opens them again. Without a set they are always open.

const settingsBox = document.getElementById("cb-settings");
const settingsBar = document.getElementById("cb-settings-bar");
const settingsToggle = document.getElementById("cb-settings-toggle");
const summaryLine = document.getElementById("cb-summary");
let settingsFolded = false;

const KEY_CHOICES = { all: "All keys", sharps: "Natural and sharp keys", flats: "Natural and flat keys" };

// "Major, Harmonic minor, Dorian · All keys · 6 scales"
function summarize(s) {
  const names = s.types.map((t) => {
    if (t.startsWith("jazz:")) return jazzType(t.slice(5))?.label;
    return { major: "Major", harmonic: "Harmonic minor", melodic: "Melodic minor" }[t];
  }).filter(Boolean);
  const types = names.length > 4 ? `${names.slice(0, 3).join(", ")} and ${names.length - 3} more` : names.join(", ");
  const note = s.keys === "one" ? parseNote(s.note) : null;
  const keys = note ? `Key of ${note.name}` : KEY_CHOICES[s.keys] || KEY_CHOICES.all;
  const count = Number.isInteger(s.count) ? `${s.count} ${s.count === 1 ? "scale" : "scales"}` : "";
  return [types, keys, count].filter(Boolean).join(" · ");
}

function syncSettingsBar() {
  const hasSet = currentSet.length > 0;
  if (!hasSet) settingsFolded = false;
  settingsBox.hidden = settingsFolded;
  settingsBar.hidden = !hasSet;
  settingsBar.classList.toggle("folded", settingsFolded);
  summaryLine.hidden = !settingsFolded;
  settingsToggle.textContent = settingsFolded ? "Edit settings" : "Hide settings";
  settingsToggle.setAttribute("aria-expanded", settingsFolded ? "false" : "true");
}

// The summary describes the settings the set on screen was made with, not later edits
function foldSettings(fold) {
  settingsFolded = fold && currentSet.length > 0;
  syncSettingsBar();
}

settingsToggle.addEventListener("click", () => foldSettings(!settingsFolded));

builder.addEventListener("submit", (event) => {
  event.preventDefault();
  const s = readSettings();
  const problem = problemWith(s);
  builderError.hidden = !problem;
  builderError.textContent = problem;
  if (problem) {
    foldSettings(false);
    return;
  }

  saveSettings(s);
  const available = pool(s).length;
  showSet(buildSet(s), []);
  summaryLine.textContent = summarize(s);
  builderNote.textContent = s.count > available
    ? `Only ${available} scales match these choices, so the set has ${available}.`
    : "";
  foldSettings(true);
  openSetModal();
});

// The arpeggio types only matter when arpeggios are wanted
function syncArpeggioBoxes() {
  const off = checked("arpeggioMode")[0] === "none";
  builder.querySelectorAll('input[name="arpeggios"]').forEach((el) => {
    el.disabled = off;
  });
}

builder.querySelectorAll('input[name="arpeggioMode"]').forEach((el) => el.addEventListener("change", syncArpeggioBoxes));

applySettings(loadSettings());

// --- Presets: named copies of the choices above, kept with the rest of the saved state (see store) ---

const PRESETS_KEY = "scale-randomizer-presets";
const MAX_PRESETS = 20;
const presetSelect = document.getElementById("preset-select");
const presetName = document.getElementById("preset-name");
const presetNote = document.getElementById("preset-note");
const presetLoad = document.getElementById("preset-load");
const presetDelete = document.getElementById("preset-delete");

function loadPresets() {
  try {
    const saved = JSON.parse(store.getItem(PRESETS_KEY));
    if (Array.isArray(saved)) {
      return saved
        .filter((p) => p && typeof p.name === "string" && p.name !== "" && p.settings && typeof p.settings === "object")
        .slice(0, MAX_PRESETS);
    }
  } catch {
    // Unreadable: no presets
  }
  return [];
}

function savePresets(list) {
  try {
    store.setItem(PRESETS_KEY, JSON.stringify(list));
  } catch {
    // Storage unavailable: the presets last until the page is closed
  }
}

// Presets are kept here too so they still work when storage is unavailable
let presets = loadPresets();

function renderPresets(selected) {
  presetSelect.innerHTML = "";
  const first = document.createElement("option");
  first.value = "";
  first.textContent = presets.length ? "Choose a preset…" : "No presets yet";
  presetSelect.appendChild(first);
  presets.forEach((p) => {
    const option = document.createElement("option");
    option.value = p.name;
    option.textContent = p.name;
    presetSelect.appendChild(option);
  });
  presetSelect.value = presets.some((p) => p.name === selected) ? selected : "";
  const none = presetSelect.value === "";
  presetLoad.disabled = none;
  presetDelete.disabled = none;
}

const presetNamed = (name) => presets.find((p) => p.name.toLowerCase() === name.toLowerCase());

presetSelect.addEventListener("change", () => {
  presetLoad.disabled = presetDelete.disabled = presetSelect.value === "";
  if (presetSelect.value) presetName.value = presetSelect.value;
  presetNote.textContent = "";
});

presetLoad.addEventListener("click", () => {
  const preset = presetNamed(presetSelect.value);
  if (!preset) return;
  applySettings({ ...DEFAULTS, ...preset.settings });
  saveSettings(readSettings());
  builderError.hidden = true;
  presetNote.textContent = `Loaded "${preset.name}". Press Make a set to use it.`;
});

presetDelete.addEventListener("click", () => {
  const preset = presetNamed(presetSelect.value);
  if (!preset || !confirm(`Delete the preset "${preset.name}"?`)) return;
  presets = presets.filter((p) => p !== preset);
  savePresets(presets);
  renderPresets("");
  presetNote.textContent = `Deleted "${preset.name}".`;
});

document.getElementById("preset-save").addEventListener("click", () => {
  const name = presetName.value.trim().replace(/\s+/g, " ");
  if (!name) {
    presetNote.textContent = "Give the preset a name first.";
    return;
  }
  const s = readSettings();
  const problem = problemWith(s);
  if (problem) {
    presetNote.textContent = `Can't save these settings yet. ${problem}`;
    return;
  }
  const existing = presetNamed(name);
  if (!existing && presets.length >= MAX_PRESETS) {
    presetNote.textContent = `You can keep up to ${MAX_PRESETS} presets. Delete one to make room.`;
    return;
  }
  const preset = { name: existing ? existing.name : name, settings: s };
  presets = existing ? presets.map((p) => (p === existing ? preset : p)) : [...presets, preset];
  presets.sort((a, b) => a.name.localeCompare(b.name));
  savePresets(presets);
  renderPresets(preset.name);
  presetName.value = preset.name;
  presetNote.textContent = existing ? `Updated "${preset.name}".` : `Saved "${preset.name}".`;
});

renderPresets("");

const savedSet = loadSet();
if (savedSet) {
  showSet(savedSet.set, savedSet.done);
  summaryLine.textContent = summarize(loadSettings());
  foldSettings(true);
}
