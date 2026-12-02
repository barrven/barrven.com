# barrven.com

Personal PHP website

## Projects

The homepage renders its project cards from [`data/projects.json`](data/projects.json).

| Project | Entry point | Description |
| --- | --- | --- |
| Scale Randomizer | `public/randomizer.php` | Shows four scales at a time to play from memory, with suggested articulations and a matching arpeggio. Renders notation with [OpenSheetMusicDisplay](https://opensheetmusicdisplay.org/) (loaded from a CDN). Tracks completed scales and flagged "problem" scales in `localStorage`, has a scale filter, and shows a progress bar. |
| Drone + Metronome | `public/drone-app` | Single-file HTML app (no `.php` extension) for long tones, scales and arpeggios. Piano or circle-of-fifths note selection, metronome, and keyboard shortcuts for octave, volume and note. |
| Tier List Maker | `public/tierlist.php` | Upload images and sort them into tiers. See the note on symlinks below. |

## Stack

- PHP, no framework and no dependency manager (no `composer.json`).
- Config comes from a git-ignored `.env`, parsed by hand in
  [`app-config.php`](app-config.php) into constants.
- No database layer is wired up yet. `.gitignore` reserves `data/*.sqlite`,
  and `app-config.php` defines `DB_*` constants, but nothing reads them.

## Layout

```
app.php             Bootstrap (config, error handling, timezone, session) + homepage HTML/CSS
app-config.php      Loads .env, defines APP_*, DB_*, *_ROOT constants
data/
  projects.json     Project cards shown on the homepage
  mxml/             ~426 MusicXML files (scales, arpeggios, articulation patterns)
public/             Web root
  index.php         Entry point; only requires ../app.php
  randomizer.php    Scale Randomizer (also serves ../data/mxml files via ?mxml=NAME)
  drone-app         Drone + Metronome app
  tierlist.php, css, js, public   Symlinks to the tier list project (see below)
  uploads/          Git-ignored runtime upload storage
logs/               Git-ignored; php-error.log is written when APP_DEBUG is false
```

### MusicXML files

`data/mxml/` holds one file per scale/arpeggio, named like
`B-flat-minor-harmonic-2-slurred-2-tongued.musicxml` or
`F-sharp-dom7.musicxml`. It sits outside the web root, so
`randomizer.php?mxml=<file>` serves it. The handler validates the name against
`[A-Za-z0-9.-]+\.musicxml`, resolves it with `realpath`, and checks the file is
directly inside `data/mxml/`.

## Setup

1. Serve `public/` as the document root (for example with XAMPP).
2. Create a `.env` in the repo root. All keys are optional:

   ```
   APP_ENV=local
   APP_DEBUG=true
   APP_URL=http://localhost
   DB_HOST=127.0.0.1
   DB_NAME=
   DB_USER=
   DB_PASS=
   ```

   With `APP_DEBUG=true` errors display in the browser. Otherwise they are
   logged to `logs/php-error.log`, so create `logs/` and make it writable.
3. Open the site. `public/index.php` loads `app.php`.

## Notes

- Timezone is hard-coded to `America/New_York` in `app.php`.
- `public/css`, `public/js`, `public/public` and `public/tierlist.php` are
  symlinks to `/var/www/html/projects/tierlist/...` on the production server.
  Git on Windows checks them out as plain text files containing the target
  path, so the Tier List Maker only works on the server. `/projects` is also
  git-ignored.
- Per project convention, all site code (PHP, JS, CSS, HTML) lives in
  `app.php`, and every PHP file starts with `declare(strict_types=1);`.
  `public/index.php` stays a bare entry point.
- Remote: `git@github.com:barrven/barrven.com.git` (`master`).
