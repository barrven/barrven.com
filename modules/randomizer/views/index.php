<?php
declare(strict_types=1);
?>
<div class="randomizer" data-jazz="<?= e($jazz) ?>"<?= $state !== null ? ' data-account="1" data-state="' . e($state) . '"' : '' ?>>
    <div class="title-row">
        <h1>Scale Randomizer</h1>
        <label class="clef-picker">Sheet music
            <select id="clef">
                <option value="bass">Bass clef</option>
                <option value="treble">Treble clef</option>
            </select>
        </label>
    </div>

    <p class="sync-status" id="sync-status" aria-live="polite">
<?php if ($state !== null): ?>
        Your progress, settings and presets are saved to your account.
<?php else: ?>
        Saved on this device only. <a href="<?= e(url(Modules\Account\Auth::loginUrl('/randomizer'))) ?>">Sign in</a> to save to your account.
<?php endif; ?>
    </p>

    <div class="tabs" role="tablist" aria-label="Scale layouts">
        <button class="tab" id="tab-audition" type="button" role="tab" aria-selected="true" aria-controls="panel-audition">CF Audition</button>
        <button class="tab" id="tab-custom" type="button" role="tab" aria-selected="false" aria-controls="panel-custom" tabindex="-1">Custom</button>
    </div>

    <section id="panel-audition" role="tabpanel" aria-labelledby="tab-audition">
        <div class="header-row">
            <p class="panel-intro">Four scales at a time, each with an articulation and an arpeggio.</p>
            <select id="filter" aria-label="Filter scales">
                <option value="all">All</option>
                <option value="major">Major</option>
                <option value="harmonic minor">Harmonic minor</option>
                <option value="melodic minor">Melodic minor</option>
                <option value="problem">Problem</option>
            </select>
        </div>
        <div class="progress">
            <div class="progress-label">
                <span id="progress-text"></span>
                <button id="reset" type="button">Reset</button>
            </div>
            <div class="progress-track">
                <div class="progress-fill" id="progress-fill"></div>
            </div>
        </div>
        <ul id="results"></ul>
        <button id="shuffle" type="button">New set</button>
    </section>

    <section id="panel-custom" role="tabpanel" aria-labelledby="tab-custom" hidden>
        <p class="panel-intro">Choose what to practise and how many scales you want, then make a set.</p>
        <div class="presets" id="presets">
            <h2 class="presets-title">Presets</h2>
            <div class="presets-row">
                <select id="preset-select" aria-label="Saved presets"></select>
                <button type="button" class="btn btn-secondary" id="preset-load">Load</button>
                <button type="button" class="btn btn-secondary" id="preset-delete">Delete</button>
            </div>
            <div class="presets-row">
                <input type="text" id="preset-name" maxlength="40" placeholder="Name this preset" aria-label="Preset name" autocomplete="off">
                <button type="button" class="btn" id="preset-save">Save current settings</button>
            </div>
            <p class="builder-note" id="preset-note" aria-live="polite"></p>
        </div>
        <div class="settings-bar" id="cb-settings-bar" hidden>
            <p class="settings-summary" id="cb-summary"></p>
            <button type="button" class="btn btn-secondary" id="cb-settings-toggle" aria-controls="cb-settings" aria-expanded="true">Hide settings</button>
        </div>
        <div class="settings" id="cb-settings">
        <form class="builder" id="builder" novalidate>
            <fieldset id="cb-types">
                <legend>Scale types</legend>
                <label><input type="checkbox" name="types" value="major"> Major</label>
                <label><input type="checkbox" name="types" value="harmonic"> Harmonic minor</label>
                <label><input type="checkbox" name="types" value="melodic"> Melodic minor</label>
                <button type="button" class="link-btn" id="cb-types-all">Select all</button>
            </fieldset>
            <fieldset>
                <legend>Keys</legend>
                <label><input type="radio" name="keys" value="all"> All keys</label>
                <label><input type="radio" name="keys" value="sharps"> Natural and sharp keys</label>
                <label><input type="radio" name="keys" value="flats"> Natural and flat keys</label>
                <label><input type="radio" name="keys" value="one"> One key:</label>
                <div class="sub-options one-key">
                    <input type="text" id="cb-note-name" name="note" list="cb-note-names" maxlength="12" placeholder="e.g. C#" aria-label="Key note name" autocomplete="off" spellcheck="false">
                    <datalist id="cb-note-names">
<?php foreach (['C', 'C♯', 'D♭', 'D', 'D♯', 'E♭', 'E', 'F', 'F♯', 'G♭', 'G', 'G♯', 'A♭', 'A', 'A♯', 'B♭', 'B', 'C♭'] as $name): ?>
                        <option value="<?= e($name) ?>"></option>
<?php endforeach; ?>
                    </datalist>
                    <span class="one-key-hint" id="cb-note-hint" aria-live="polite"></span>
                </div>
            </fieldset>
            <fieldset id="cb-articulations">
                <legend>Articulations</legend>
            </fieldset>
            <fieldset id="cb-arpeggio-group">
                <legend>Arpeggios</legend>
                <label><input type="radio" name="arpeggioMode" value="none"> No arpeggios</label>
                <label><input type="radio" name="arpeggioMode" value="some"> An arpeggio with each scale, chosen from:</label>
                <div class="sub-options">
                    <label><input type="checkbox" name="arpeggios" value="Arpeggio"> Arpeggio of the scale</label>
                    <label><input type="checkbox" name="arpeggios" value="Dominant 7th"> Dominant 7th</label>
                    <label><input type="checkbox" name="arpeggios" value="Diminished 7th"> Diminished 7th</label>
                </div>
            </fieldset>
            <label class="count-field">Number of scales
                <input type="number" id="cb-count" name="count" min="1" max="30" inputmode="numeric">
            </label>
        </form>
        </div>
        <p class="builder-error" id="cb-error" role="alert" hidden></p>
        <div class="set-actions">
            <button id="cb-generate" type="submit" form="builder">Make a set</button>
            <button id="cb-show-set" type="button" class="btn btn-secondary" hidden>Show the set</button>
        </div>
        <div class="etude" id="cb-etude" hidden>
            <h2 class="etude-title">Etude</h2>
<?php if ($state !== null): ?>
            <p class="etude-intro">Have an etude written for this set: a short study that uses every scale, arpeggio and articulation in it (up to <?= e((string) Modules\Randomizer\EtudePrompt::MAX_SCALES) ?> scales). It is written by AI, so check it as you play, and it can take up to a minute.</p>
            <div class="etude-variation">
                <div class="etude-variation-head">
                    <label for="cb-etude-variation">How varied</label>
                    <output for="cb-etude-variation" id="cb-etude-variation-out"><?= e(Modules\Randomizer\EtudePrompt::VARIATION_LABELS[Modules\Randomizer\EtudePrompt::DEFAULT_VARIATION]) ?></output>
                </div>
                <input type="range" id="cb-etude-variation" min="0" max="<?= e((string) Modules\Randomizer\EtudePrompt::MAX_VARIATION) ?>" step="1" value="<?= e((string) Modules\Randomizer\EtudePrompt::DEFAULT_VARIATION) ?>" data-labels="<?= e(json_encode(Modules\Randomizer\EtudePrompt::VARIATION_LABELS, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) ?>">
                <div class="etude-variation-ends" aria-hidden="true">
                    <span>Scales and arpeggios written straight out</span>
                    <span>New patterns from the same notes</span>
                </div>
            </div>
            <div class="etude-actions">
                <button type="button" class="btn" id="cb-etude-make">Write an etude</button>
                <button type="button" class="btn btn-secondary" id="cb-etude-open" hidden>Open the last etude</button>
            </div>
            <div class="progress etude-progress" id="cb-etude-progress" hidden>
                <div class="progress-label">
                    <span id="cb-etude-progress-text">Writing your etude…</span>
                    <span id="cb-etude-progress-time"></span>
                </div>
                <div class="progress-track" id="cb-etude-progress-bar" role="progressbar" aria-label="Writing the etude" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0">
                    <div class="progress-fill" id="cb-etude-progress-fill"></div>
                </div>
            </div>
            <p class="builder-note" id="cb-etude-status" role="status" aria-live="polite"></p>
            <div class="etude-saved" id="cb-etude-saved" data-etudes="<?= e($etudes) ?>" data-max="<?= e((string) Modules\Randomizer\EtudeLibrary::MAX) ?>" hidden>
                <h3 class="etude-saved-title">Your saved etudes</h3>
                <ul class="etude-saved-list" id="cb-etude-saved-list"></ul>
            </div>
<?php else: ?>
            <p class="etude-intro"><a href="<?= e(url(Modules\Account\Auth::loginUrl('/randomizer'))) ?>">Sign in</a> to have an AI-written etude made from this set, using all its scales, arpeggios and articulations.</p>
<?php endif; ?>
        </div>
    </section>

    <p class="feedback-row">
        <button type="button" class="feedback-open" data-feedback-open>Send feedback</button>
    </p>

    <div class="dialog-overlay" id="feedbackDialog" hidden>
        <div class="dialog" role="dialog" aria-modal="true" aria-labelledby="feedbackTitle">
            <div class="dialog-header">
                <h2 id="feedbackTitle">Send feedback</h2>
                <button type="button" class="dialog-close" data-close-dialog aria-label="Close">&times;</button>
            </div>
            <form id="feedbackForm" data-url="<?= e(url('/randomizer/feedback')) ?>">
                <p class="feedback-intro">About the Scale Randomizer: something broken, a wrong note, an idea. It goes straight to me.</p>
                <div class="field">
                    <label for="feedbackType">What kind?</label>
                    <select class="input" id="feedbackType" name="type">
                        <option value="idea">An idea</option>
                        <option value="bug">Something is broken</option>
                        <option value="question">A question</option>
                        <option value="praise">Something I like</option>
                        <option value="other">Other</option>
                    </select>
                </div>
                <div class="field">
                    <label for="feedbackMessage">Your feedback</label>
                    <textarea class="input" id="feedbackMessage" name="message" rows="5" maxlength="5000" required></textarea>
                </div>
                <div class="field">
                    <label for="feedbackEmail">Email (optional, only if you want a reply)</label>
                    <input class="input" type="email" id="feedbackEmail" name="email" maxlength="200" autocomplete="email">
                </div>
                <div class="field" id="feedbackCaptcha" data-sitekey="<?= e((string) getenv('TURNSTILE_SITE_KEY')) ?>"></div>
                <div class="contact-hp" aria-hidden="true">
                    <label>Leave this empty <input type="text" name="website" tabindex="-1" autocomplete="off"></label>
                </div>
                <p class="alert alert-error" data-form-error hidden></p>
                <p class="alert alert-success" data-form-success hidden>Thanks! Your feedback has been sent.</p>
                <button type="submit" class="btn btn-block">Send feedback</button>
            </form>
        </div>
    </div>

    <div class="modal-overlay" id="set-modal" hidden>
        <div class="modal set-modal" role="dialog" aria-modal="true" aria-labelledby="set-modal-title">
            <div class="modal-header">
                <h2 id="set-modal-title">Your set</h2>
                <button class="modal-close" id="set-modal-close" type="button" aria-label="Close">&times;</button>
            </div>
            <div class="modal-body">
                <p class="builder-note" id="cb-note" aria-live="polite"></p>
                <div class="progress" id="cb-progress" hidden>
                    <div class="progress-label">
                        <span id="cb-progress-text"></span>
                        <button id="cb-reset" type="button">Reset</button>
                    </div>
                    <div class="progress-track">
                        <div class="progress-fill" id="cb-progress-fill"></div>
                    </div>
                </div>
                <ul id="cb-results" class="results"></ul>
            </div>
        </div>
    </div>

    <div class="modal-overlay" id="sheet-modal" hidden>
        <div class="modal" role="dialog" aria-modal="true" aria-labelledby="modal-title">
            <div class="modal-header">
                <h2 id="modal-title"></h2>
                <button class="modal-close" id="modal-close" type="button" aria-label="Close">&times;</button>
            </div>
            <div class="modal-body">
                <div class="player-bar">
                    <label for="tempo">Tempo</label>
                    <input type="range" id="tempo" min="40" max="208" step="4" value="80">
                    <output for="tempo" id="tempo-out">80</output><span class="player-unit">BPM</span>
                </div>
                <div class="player-options">
                    <label><input type="checkbox" id="metronome"> Metronome</label>
                    <label><input type="checkbox" id="count-in"> Count-in (one bar)</label>
                    <label>Sound <select id="instrument"></select></label>
                </div>
                <div class="sheet-tools">
                    <div class="sheet-size" role="group" aria-label="Size of the music">
                        <span class="sheet-size-label" aria-hidden="true">Size</span>
                        <button type="button" class="size-btn" id="zoom-out" aria-label="Smaller">&minus;</button>
                        <select id="sheet-zoom" aria-label="Size of the music">
                            <option value="fit">Fit to width</option>
<?php foreach (['0.5', '0.6', '0.7', '0.8', '0.9', '1', '1.2', '1.4'] as $zoom): ?>
                            <option value="<?= e($zoom) ?>"><?= e((string) round((float) $zoom * 100)) ?>%</option>
<?php endforeach; ?>
                        </select>
                        <button type="button" class="size-btn" id="zoom-in" aria-label="Larger">+</button>
                    </div>
                    <div class="etude-tools" id="etude-tools" hidden>
                        <button type="button" class="btn btn-secondary" id="etude-pdf">Download PDF</button>
<?php if ($state !== null): ?>
                        <button type="button" class="btn" id="etude-save">Save to my etudes</button>
<?php endif; ?>
                    </div>
                </div>
                <p class="builder-note etude-save-status" id="etude-save-status" role="status" aria-live="polite"></p>
                <div class="sheet-section">
                    <div class="sheet-heading">
                        <h3 id="scale-heading">Scale</h3>
                        <button type="button" class="play-btn" data-play="osmd-scale">&#9654; Play</button>
                    </div>
                    <div id="osmd-scale" class="osmd-container"></div>
                </div>
                <div class="sheet-section" id="arpeggio-section">
                    <div class="sheet-heading">
                        <h3 id="arpeggio-heading">Arpeggio</h3>
                        <button type="button" class="play-btn" data-play="osmd-arpeggio">&#9654; Play</button>
                    </div>
                    <div id="osmd-arpeggio" class="osmd-container"></div>
                </div>
            </div>
        </div>
    </div>
</div>
