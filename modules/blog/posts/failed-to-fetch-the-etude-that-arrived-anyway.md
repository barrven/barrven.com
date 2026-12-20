---
title: "Failed to fetch," and the etude that arrived anyway
date: 2026-12-20
tags: [site, music, claude, lessons]
summary: My scale randomizer can now ask Claude to write an etude. On my phone it kept saying "Failed to fetch," even though the server logs showed every etude written and sent. The fix was to stop counting on one long request surviving.
---

## The feature

The [scale randomizer](/randomizer) has a Custom tab where you build a set of scales: the keys, the scale types, the articulations, the arpeggios. This week it got a **Write an etude** button. A signed-in account sends the set to the server, the server asks Claude for a short study that works through every scale in order, and the etude opens in the sheet music window, in bass clef or B-flat trumpet treble clef, ready to play on the built-in synth.

Then I tried it on my phone.

## The mystery

On Android Chrome, the button spun for a while and then said **Failed to fetch**. Not once, but on every try that day.

"Failed to fetch" is the browser's least helpful error. It means the request didn't get an answer, without saying why. So the first thing was to look at what the server thought had happened.

The server logs said everything was fine. Every etude request that day had been answered with a **200** and a complete score of 40 to 50 KB. The model had written the music, the server had checked it and sent it back. It just never reached the phone.

## Where the answer went

Writing an etude takes a while, often close to a minute. That's fine on a laptop sitting on a desk. A phone is a different place to wait:

- **Phones drop long requests.** Lock the screen or switch to another app while you wait, and the browser can give up on the connection. A minute is plenty of time to glance at a message.
- **Cloudflare has a clock.** The site sits behind Cloudflare, which cuts any request that runs longer than 100 seconds. A big set on a slow day could get close.

In both cases the server never finds out. It finishes its work, writes its answer into a connection nobody is holding anymore, and logs a happy 200. The browser only knows it was left waiting, so it says "Failed to fetch."

The bug wasn't in the etude code at all. It was in the assumption that one HTTP request would survive for a minute on a phone.

## The fix: make the etude a job

Instead of making the request more patient, the page stopped depending on it.

**The page names the etude before it asks for it.** Each request carries a random id the browser makes up. That id is the etude's name from then on.

**The server finishes no matter what.** PHP normally stops a script when the browser goes away. `ignore_user_abort(true)` tells it to keep going, and the time limit is raised past the length of the API call. The result, or the error, is stored under that id in an `etude_jobs` table. A job belongs to the account that asked for it, is kept for a day, and is erased with the account.

**The page can come back for it.** A new route, `GET /randomizer/etude/{id}`, answers `pending`, `done` with the etude, or `failed` with a message. When the original request comes back with nothing, or with one of Cloudflare's 502, 504 or 52x errors, or simply hasn't answered after 100 seconds, the page switches to asking that route every three seconds. It pauses while the tab is hidden, and it picks up where it left off after a reload, so even closing and reopening the page doesn't lose the etude.

**Asking twice costs nothing.** If the same id is sent again, the server answers from the stored result. It never calls the model a second time and never counts against the hourly limit twice. That matters, because each etude costs real money in API calls.

A few smaller things came along with it: the session lock is released while the model writes, so the rest of the site doesn't freeze for that account, and the API call has its own 85-second timeout, so it gives up before Cloudflare does.

## Testing a connection that breaks

You can't wait for a phone to drop a connection to test this, so the tests break it on purpose. In a browser driven by Playwright, with a canned etude standing in for the model:

- **The server finishes, but the answer is dropped.** The page collected the etude three seconds later and opened it.
- **The request never reaches the server.** The page says the connection was lost before the etude was started, and to try again.
- **The page is reloaded while waiting.** The progress bar comes back, and the etude opens once it's collected.

## A progress bar, while I was there

A minute of a spinning button feels broken even when nothing is. The same change added a progress bar under the button, with a label for each stage: "Reading your set…", "Composing the etude…", "Writing out the notes…", "Checking the music…", and the seconds so far.

It's honest about being an estimate. The server sends the etude back in one piece, so there's no real progress to report. The bar fills to 90% over the usual time for a set that size (20 seconds plus 6 per scale), then creeps toward 98% and says "Taking a little longer than usual…" if the answer is late.

## What I'd tell someone else

- **A 200 in the logs isn't a delivered answer.** The server only knows it sent something. If the user saw an error and the log says success, the answer was lost on the way back.
- **Don't make a phone hold a request for a minute.** If the work is slow, give it a name, let the server finish on its own, and let the client come back for the result.
- **Know your proxy's limits.** Cloudflare's 100 seconds is easy to forget until a request hits it.
- **Make retries free.** Once the client can ask again, make sure asking again can't do the expensive part twice.
- **Break the connection on purpose in tests.** The happy path was never the problem.

Next time I'll write about the other half of this feature: how the site asks an AI for sheet music without ever trusting the sheet music it sends back.
