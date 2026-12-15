// Scale Randomizer: plays the sheet music in the open window. It reads the notes from the MusicXML text that
// randomizer.js already fetched for the sheet (sheetXml) and plays them with a small synthesiser built on the Web
// Audio API, on the instrument chosen in the window (brass by default), so nothing is downloaded and no sound
// files are needed.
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
  // whether it is joined to the note before by a slur. Tied notes are played as one.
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
        const midi = STEP[step] + alter + 12 * (octave + 1);
        const previous = notes[notes.length - 1];
        // A note tied on from the one before (etudes split long notes at barlines) only lengthens it
        if (el.querySelector('tie[type="stop"]') && previous && previous.midi === midi
          && Math.abs(previous.start + previous.beats - at) < 1e-6) {
          previous.beats += beats;
        } else {
          notes.push({
            midi,
            start: at,
            beats,
            legato: slurred && !slurStart,
          });
        }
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

  // The sounds the player can use, all made by the synthesiser below (no samples). Each note is a few
  // oscillators (`waves`: wave type, frequency ratio to the note, detune in cents, level), shaped by an envelope:
  // it rises to `peak` in `attack` seconds (tongued, slurred), then settles towards `sustain` × peak with time
  // constant `decay` (0 sustain: a struck or plucked note that dies away), and fades with time constant `release`
  // when it ends. A detached note sounds for `gate` × its written length. `filter` is a low-pass filter that moves
  // from `from` to `to` × the note's frequency over `time` seconds; `vibrato` wobbles the pitch by `cents` at `rate`
  // Hz after `delay` seconds. Every sound plays at the written (or trumpet's sounding) pitch.
  const INSTRUMENTS = {
    brass: {
      label: "Brass",
      waves: [{ type: "sawtooth" }, { type: "sawtooth", detune: 7 }],
      peak: 0.9, attack: [0.012, 0.035], sustain: 0.78, decay: 0.08, release: 0.015, gate: 0.9,
      filter: { q: 1.2, from: 2, to: 6, time: 0.09 },
    },
    piano: {
      label: "Electric piano",
      waves: [{ type: "triangle" }, { type: "sine", ratio: 2, level: 0.35 }, { type: "sine", ratio: 3, level: 0.12 }],
      peak: 1.3, attack: [0.005, 0.005], sustain: 0, decay: 0.5, release: 0.04, gate: 0.95,
    },
    organ: {
      label: "Organ",
      waves: [
        { type: "sine" }, { type: "sine", ratio: 2, level: 0.55 }, { type: "sine", ratio: 3, level: 0.3 },
        { type: "sine", ratio: 4, level: 0.25 }, { type: "sine", ratio: 8, level: 0.12 },
      ],
      peak: 0.6, attack: [0.008, 0.008], sustain: 1, decay: 0.05, release: 0.02, gate: 0.92,
    },
    flute: {
      label: "Flute",
      waves: [{ type: "sine" }, { type: "triangle", ratio: 2, level: 0.08 }, { type: "sine", ratio: 3, level: 0.04 }],
      peak: 0.95, attack: [0.05, 0.07], sustain: 0.85, decay: 0.1, release: 0.04, gate: 0.9,
      vibrato: { rate: 5, cents: 12, delay: 0.15 },
    },
    clarinet: {
      label: "Clarinet",
      waves: [{ type: "square" }],
      peak: 0.7, attack: [0.02, 0.04], sustain: 0.85, decay: 0.1, release: 0.025, gate: 0.9,
      filter: { q: 0.7, from: 2.5, to: 4, time: 0.06 },
    },
    strings: {
      label: "Strings",
      waves: [{ type: "sawtooth", detune: -9 }, { type: "sawtooth" }, { type: "sawtooth", detune: 9 }],
      peak: 0.7, attack: [0.07, 0.1], sustain: 0.9, decay: 0.15, release: 0.07, gate: 0.94,
      filter: { q: 0.7, from: 3, to: 4.5, time: 0.12 },
      vibrato: { rate: 5.5, cents: 10, delay: 0.2 },
    },
    marimba: {
      label: "Marimba",
      waves: [{ type: "sine" }, { type: "sine", ratio: 4, level: 0.25 }, { type: "sine", ratio: 10, level: 0.05 }],
      peak: 1.5, attack: [0.003, 0.003], sustain: 0, decay: 0.22, release: 0.05, gate: 1,
    },
    guitar: {
      label: "Guitar",
      waves: [{ type: "sawtooth" }, { type: "triangle", ratio: 2, level: 0.3 }],
      peak: 1.7, attack: [0.004, 0.004], sustain: 0, decay: 0.55, release: 0.04, gate: 0.97,
      filter: { q: 1, from: 9, to: 1.6, time: 0.6 },
    },
    sine: {
      label: "Pure tone",
      waves: [{ type: "sine" }],
      peak: 0.9, attack: [0.01, 0.03], sustain: 0.9, decay: 0.1, release: 0.02, gate: 0.9,
    },
  };
  const DEFAULT_INSTRUMENT = "brass";

  // One note on the chosen instrument. A tongued note starts crisply and stops a little short; a slurred one
  // starts softly and runs on into the next.
  function voice(sound, frequency, when, length, legato) {
    const attack = sound.attack[legato ? 1 : 0];
    const end = when + (legato ? length + 0.015 : length * sound.gate);

    const gain = context.createGain();
    gain.gain.setValueAtTime(0.0001, when);
    gain.gain.linearRampToValueAtTime(sound.peak, when + attack);
    gain.gain.setTargetAtTime(Math.max(sound.peak * sound.sustain, 0.0001), when + attack, sound.decay);
    gain.gain.setTargetAtTime(0.0001, Math.max(when + attack, end), sound.release);
    const silent = end + sound.release * 6;

    let input = gain;
    if (sound.filter) {
      const f = sound.filter;
      const filter = context.createBiquadFilter();
      filter.type = "lowpass";
      filter.Q.value = f.q;
      filter.frequency.setValueAtTime(Math.min(frequency * f.from, 9000), when);
      filter.frequency.exponentialRampToValueAtTime(Math.min(frequency * f.to, 9000), when + f.time);
      filter.connect(gain);
      input = filter;
    }

    let lfo = null;
    let depth = null;
    if (sound.vibrato) {
      const v = sound.vibrato;
      lfo = context.createOscillator();
      lfo.frequency.value = v.rate;
      depth = context.createGain();
      depth.gain.setValueAtTime(0, when);
      depth.gain.setValueAtTime(0, when + v.delay);
      depth.gain.linearRampToValueAtTime(v.cents, when + v.delay + 0.3);
      lfo.connect(depth);
    }

    const oscillators = sound.waves
      .filter((w) => frequency * (w.ratio || 1) < 16000)
      .map((w) => {
        const osc = context.createOscillator();
        osc.type = w.type;
        osc.frequency.value = frequency * (w.ratio || 1);
        osc.detune.value = w.detune || 0;
        if (depth) depth.connect(osc.detune);
        let out = osc;
        if (w.level !== undefined) {
          out = context.createGain();
          out.gain.value = w.level;
          osc.connect(out);
        }
        out.connect(input);
        osc.start(when);
        osc.stop(silent);
        return osc;
      });
    if (lfo) {
      lfo.start(when);
      lfo.stop(silent);
      oscillators.push(lfo);
    }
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
    const sound = INSTRUMENTS[instrument.value] || INSTRUMENTS[DEFAULT_INSTRUMENT];
    const begin = context.currentTime + 0.12;
    const last = notes[notes.length - 1];
    const total = last.start + last.beats;            // beats of music

    notes.forEach((n) => {
      const frequency = 440 * 2 ** ((n.midi + transpose - 69) / 12);
      voice(sound, frequency, begin + (countIn + n.start) * beat, n.beats * beat, n.legato);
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
    const saved = Number(store.getItem(TEMPO_KEY));
    if (saved >= Number(tempo.min) && saved <= Number(tempo.max)) tempo.value = String(saved);
  } catch {
    // Storage unavailable: use the default tempo
  }
  tempoOut.textContent = tempo.value;
  tempo.addEventListener("input", () => {
    tempoOut.textContent = tempo.value;
    try {
      store.setItem(TEMPO_KEY, tempo.value);
    } catch {
      // Storage unavailable: the tempo lasts until the page is closed
    }
  });

  // The instrument menu, filled from INSTRUMENTS
  const instrument = document.getElementById("instrument");
  Object.entries(INSTRUMENTS).forEach(([id, sound]) => instrument.add(new Option(sound.label, id)));
  instrument.value = DEFAULT_INSTRUMENT;

  // Metronome, count-in and the instrument are remembered
  const options = ["metronome", "count-in"].map((id) => document.getElementById(id));
  try {
    const saved = JSON.parse(store.getItem(OPTIONS_KEY)) || {};
    options.forEach((box) => {
      box.checked = saved[box.id] === true;
    });
    if (Object.hasOwn(INSTRUMENTS, saved.instrument)) instrument.value = saved.instrument;
  } catch {
    // Unreadable or unavailable: both start off, on the default instrument
  }
  function saveOptions() {
    try {
      const saved = Object.fromEntries(options.map((b) => [b.id, b.checked]));
      saved.instrument = instrument.value;
      store.setItem(OPTIONS_KEY, JSON.stringify(saved));
    } catch {
      // Storage unavailable: the choice lasts until the page is closed
    }
  }
  options.forEach((box) => box.addEventListener("change", saveOptions));

  // A new instrument is heard at once: music that is playing starts again on it
  instrument.addEventListener("change", () => {
    saveOptions();
    if (playing) {
      const button = playing;
      stop();
      play(button, document.getElementById(button.dataset.play));
    }
  });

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
