// Scale Randomizer, "Custom" tab: the player picks scale types, keys, articulations, arpeggios and
// how many scales, and gets a random set to match. Loaded after randomizer.js, whose helpers
// (lists, pick, sample, openSheetMusic) it shares.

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
  try {
    localStorage.setItem(TAB_KEY, tab.id);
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
  const saved = tabs.find((t) => t.id === localStorage.getItem(TAB_KEY));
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
  articulations: [...lists.articulations],
  arpeggioMode: "some",
  arpeggios: ["Arpeggio"],
  count: 6,
};

const builder = document.getElementById("builder");
const builderResults = document.getElementById("cb-results");
const builderNote = document.getElementById("cb-note");
const builderError = document.getElementById("cb-error");
const countInput = document.getElementById("cb-count");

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
  countInput.value = s.count;
}

function loadSettings() {
  try {
    const saved = JSON.parse(localStorage.getItem(BUILDER_KEY));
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
    localStorage.setItem(BUILDER_KEY, JSON.stringify(s));
  } catch {
    // Storage unavailable: the choices last until the page is closed
  }
}

// Natural keys (A minor, C major) belong to both the sharp and the flat group
function keysFor(s) {
  return lists.keys.filter((key) => {
    const isMinor = key.endsWith("minor");
    if (isMinor && !s.types.some((t) => t === "harmonic" || t === "melodic")) return false;
    if (!isMinor && !s.types.includes("major")) return false;
    if (s.keys === "sharps") return !key.includes("♭");
    if (s.keys === "flats") return !key.includes("♯");
    return true;
  });
}

function problemWith(s) {
  if (s.types.length === 0) return "Choose at least one scale type.";
  if (s.articulations.length === 0) return "Choose at least one articulation.";
  if (s.arpeggioMode === "some" && s.arpeggios.length === 0) return "Choose at least one arpeggio, or pick No arpeggios.";
  if (!Number.isInteger(s.count) || s.count < 1 || s.count > MAX_SCALES) {
    return `Number of scales must be between 1 and ${MAX_SCALES}.`;
  }
  return "";
}

function buildSet(s) {
  const minorForms = s.types.filter((t) => t !== "major").map((t) => (t === "harmonic" ? "Harmonic" : "Melodic"));
  return sample(keysFor(s), s.count).map((key) => ({
    key,
    form: key.endsWith("minor") ? pick(minorForms) : null,
    articulation: pick(s.articulations),
    arpeggio: null,
  })).map((item) => {
    return { ...item, arpeggio: s.arpeggioMode === "none" ? null : pick(s.arpeggios) };
  });
}

function renderBuilder(set) {
  builderResults.innerHTML = "";
  set.forEach(({ key, form, articulation, arpeggio }, i) => {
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
      <button class="sheet-toggle" type="button">View sheet music</button>`;
    li.querySelector(".key").textContent = key;
    li.querySelector(".minor-form").textContent = form || " ";
    if (!form) li.querySelector(".minor-form").setAttribute("aria-hidden", "true");
    li.querySelector(".articulation").textContent = articulation;
    const arpeggioLine = li.querySelector(".arpeggio");
    if (arpeggio) arpeggioLine.textContent = arpeggio;
    else arpeggioLine.remove();
    li.querySelector(".sheet-toggle").addEventListener("click", () => {
      openSheetMusic(li, key, form, articulation, arpeggio);
    });
    builderResults.appendChild(li);
  });
}

builder.addEventListener("submit", (event) => {
  event.preventDefault();
  const s = readSettings();
  const problem = problemWith(s);
  builderError.hidden = !problem;
  builderError.textContent = problem;
  if (problem) return;

  saveSettings(s);
  const available = keysFor(s).length;
  const set = buildSet(s);
  renderBuilder(set);
  builderNote.textContent = s.count > available
    ? `Only ${available} keys match these choices, so the set has ${available} scales.`
    : "";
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
