// Scale Randomizer: plays the sheet music in the open window. It reads the notes from the MusicXML text that
// randomizer.js already fetched for the sheet (sheetXml) and plays them with a small brass-like synthesiser
// built on the Web Audio API, so nothing is downloaded and no sound files are needed.
//
// Sounding pitch: the bass clef files are written for a non-transposing instrument (trombone, euphonium), so
// they sound as written. The treble clef files are written for B-flat trumpet, which sounds a major second lower.

const player = (() => {
  const TEMPO_KEY = "scale-randomizer-tempo";
  const TRUMPET_TRANSPOSE = -2;      // semitones from written to sounding
  const STEP = { C: 0, D: 2, E: 4, F: 5, G: 7, A: 9, B: 11 };
  const BEATS_PER_BAR = 4;           // every file is in 4/4
  const OPTIONS_KEY = "scale-randomizer-player-options";

  let context = null;
  let output = null;
  let voices = [];                   // what is scheduled, so Stop can silence it
  let timer = null;
  let playing = null;                // the button that is playing

  // The notes of a MusicXML file: when each starts and how long it lasts, in beats (quarter notes), with
  // whether it is joined to the note before by a slur.
  function parse(xml) {
    const doc = new DOMParser().parseFromString(xml, "application/xml");
    if (doc.querySelector("parsererror")) return [];
    const divisions = Number(doc.querySelector("divisions")?.textContent) || 1;
    const notes = [];
    let at = 0;
    let slurred = false;
    doc.querySelectorAll("part > measure > note").forEach((el) => {
      const beats = Number(el.querySelector("duration")?.textContent) / divisions;
      const pitch = el.querySelector("pitch");
      const slurStart = el.querySelector('slur[type="start"]') !== null;
      const slurStop = el.querySelector('slur[type="stop"]') !== null;
      if (pitch) {
        const step = pitch.querySelector("step").textContent;
        const alter = Number(pitch.querySelector("alter")?.textContent) || 0;
        const octave = Number(pitch.querySelector("octave").textContent);
        notes.push({
          midi: STEP[step] + alter + 12 * (octave + 1),
          start: at,
          beats,
          legato: slurred && !slurStart,
        });
      }
      if (slurStart) slurred = true;
      if (slurStop) slurred = false;
      at += beats;
    });
    return notes;
  }

  function ensureContext() {
    if (!context) {
      const Audio = window.AudioContext || window.webkitAudioContext;
      if (!Audio) return false;
      context = new Audio();
      output = context.createDynamicsCompressor();
      const master = context.createGain();
      master.gain.value = 0.35;
      master.connect(output);
      output.connect(context.destination);
      output.master = master;
    }
    if (context.state === "suspended") context.resume();
    return true;
  }

  // One brass-like note: two slightly detuned sawtooth waves through a low-pass filter that opens as the note
  // speaks. A tongued note starts crisply and stops a little short; a slurred one starts softly and runs on.
  function voice(frequency, when, length, legato) {
    const attack = legato ? 0.035 : 0.012;
    const gate = legato ? length + 0.015 : length * 0.9;
    const end = when + gate;

    const gain = context.createGain();
    gain.gain.setValueAtTime(0.0001, when);
    gain.gain.linearRampToValueAtTime(0.9, when + attack);
    gain.gain.setTargetAtTime(0.7, when + attack, 0.08);
    gain.gain.setValueAtTime(0.7, Math.max(when + attack, end - 0.05));
    gain.gain.linearRampToValueAtTime(0.0001, end);

    const filter = context.createBiquadFilter();
    filter.type = "lowpass";
    filter.Q.value = 1.2;
    filter.frequency.setValueAtTime(frequency * 2, when);
    filter.frequency.linearRampToValueAtTime(Math.min(frequency * 6, 9000), when + 0.09);

    const oscillators = [0, 7].map((cents) => {
      const osc = context.createOscillator();
      osc.type = "sawtooth";
      osc.frequency.value = frequency;
      osc.detune.value = cents;
      osc.connect(filter);
      osc.start(when);
      osc.stop(end + 0.05);
      return osc;
    });
    filter.connect(gain);
    gain.connect(output.master);
    voices.push({ oscillators, gain });
  }

  // A metronome click: a short burst, higher on the first beat of each bar
  function click(when, accent) {
    const osc = context.createOscillator();
    const gain = context.createGain();
    osc.type = "square";
    osc.frequency.value = accent ? 1500 : 1000;
    gain.gain.setValueAtTime(accent ? 0.5 : 0.32, when);
    gain.gain.exponentialRampToValueAtTime(0.0001, when + 0.05);
    osc.connect(gain);
    gain.connect(output.master);
    osc.start(when);
    osc.stop(when + 0.06);
    voices.push({ oscillators: [osc], gain });
  }

  function stop() {
    clearTimeout(timer);
    timer = null;
    if (context) {
      voices.forEach(({ oscillators, gain }) => {
        const now = context.currentTime;
        gain.gain.cancelScheduledValues(now);
        gain.gain.setTargetAtTime(0.0001, now, 0.015);
        oscillators.forEach((osc) => {
          try {
            osc.stop(now + 0.1);
          } catch {
            // Already stopped
          }
        });
      });
    }
    voices = [];
    if (playing) {
      playing.textContent = "▶ Play";
      playing.classList.remove("playing");
      playing = null;
    }
  }

  function play(button, container) {
    if (playing === button) {
      stop();
      return;
    }
    stop();
    const xml = sheetXml.get(container);
    const notes = xml ? parse(xml) : [];
    if (notes.length === 0 || !ensureContext()) {
      button.textContent = "Not available";
      setTimeout(() => {
        button.textContent = "▶ Play";
      }, 1500);
      return;
    }

    const bpm = Number(document.getElementById("tempo").value) || 80;
    const beat = 60 / bpm;
    const transpose = currentClef === "treble" ? TRUMPET_TRANSPOSE : 0;
    const countIn = document.getElementById("count-in").checked ? BEATS_PER_BAR : 0;
    const metronome = document.getElementById("metronome").checked;
    const begin = context.currentTime + 0.12;
    const last = notes[notes.length - 1];
    const total = last.start + last.beats;            // beats of music

    notes.forEach((n) => {
      const frequency = 440 * 2 ** ((n.midi + transpose - 69) / 12);
      voice(frequency, begin + (countIn + n.start) * beat, n.beats * beat, n.legato);
    });
    // Clicks on every beat of the count-in, then of the music too when the metronome is on
    const clicks = countIn + (metronome ? Math.ceil(total - 1e-6) : 0);
    for (let i = 0; i < clicks; i++) {
      click(begin + i * beat, i % BEATS_PER_BAR === 0);
    }

    playing = button;
    button.textContent = "■ Stop";
    button.classList.add("playing");
    timer = setTimeout(stop, ((countIn + total) * beat + 0.5) * 1000);
  }

  // --- The window's controls ---

  const tempo = document.getElementById("tempo");
  const tempoOut = document.getElementById("tempo-out");
  try {
    const saved = Number(localStorage.getItem(TEMPO_KEY));
    if (saved >= Number(tempo.min) && saved <= Number(tempo.max)) tempo.value = String(saved);
  } catch {
    // Storage unavailable: use the default tempo
  }
  tempoOut.textContent = tempo.value;
  tempo.addEventListener("input", () => {
    tempoOut.textContent = tempo.value;
    try {
      localStorage.setItem(TEMPO_KEY, tempo.value);
    } catch {
      // Storage unavailable: the tempo lasts until the page is closed
    }
  });

  // Metronome and count-in are remembered
  const options = ["metronome", "count-in"].map((id) => document.getElementById(id));
  try {
    const saved = JSON.parse(localStorage.getItem(OPTIONS_KEY)) || {};
    options.forEach((box) => {
      box.checked = saved[box.id] === true;
    });
  } catch {
    // Unreadable or unavailable: both start off
  }
  options.forEach((box) => box.addEventListener("change", () => {
    try {
      localStorage.setItem(OPTIONS_KEY, JSON.stringify(Object.fromEntries(options.map((b) => [b.id, b.checked]))));
    } catch {
      // Storage unavailable: the choice lasts until the page is closed
    }
  }));

  document.querySelectorAll("[data-play]").forEach((button) => {
    button.addEventListener("click", () => play(button, document.getElementById(button.dataset.play)));
  });

  // Closing the window, switching tabs and opening other music all silence it
  new MutationObserver(stop).observe(modal, { attributes: true, attributeFilter: ["hidden"] });
  [scaleContainer, arpeggioContainer].forEach((container) => {
    new MutationObserver(stop).observe(container, { childList: true });
  });

  return { stop, parse };
})();
