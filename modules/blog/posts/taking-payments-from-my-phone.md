---
title: Taking payments on a no-framework PHP site, from my phone on a Saturday
date: 2026-12-13
tags: [meta, site, stripe, lessons]
summary: I added Stripe donations to this site from my phone while my daughter slept. Along the way: an agent that couldn't see its tools, a webhook that returned 200 and did nothing, and a bug in my own key check.
---

## Why, and how it actually got done

I've always wanted to try adding payments. So of course the perfect day to work
on it was a Saturday, sitting on the couch on my phone while my daughter slept
upstairs. I set the whole thing up from mobile only, in between housework.

Claude did the integration work. I did the Stripe side: I set up the account, the
API keys and their permissions, and the settings that make sure donors get
emailed receipts. I also set up a separate phone number to appear on the receipt
for customer service, because I didn't want my own number printed on every
receipt.

I really liked how agent-friendly Stripe has made it. There's an easy way to copy
and paste setup instructions straight into an agent chat, and a sandbox comes
included by default for testing, so nothing I did while learning could touch real
money.

## The site, and the goal

barrven.com is a small hand-built PHP site: no framework, no Composer, one SQLite
database per module, and its own site accounts. It sits behind Cloudflare on
Apache. Its rules matter here: no inline JavaScript (the Content Security Policy
forbids it), a CSRF token on every POST, secrets only in a git-ignored `.env`.

I scoped the first goal down to donations: one-time or monthly gifts, no sign-in
needed. Subscriptions and plans for signed-in users can come later.

Stripe suggests starting from a copy-and-paste prompt for coding agents. It reads
like a checklist: install the Stripe plugin, connect to Stripe's MCP server, and
use their `stripe_implementation_planner` tool to produce a plan *before* any
code is written. That is a good instinct. It's also the part that fought back.

## Part one: getting an agent connected

Before installing anything, the agent searched the repo for existing Stripe code
and found nothing, a clean slate. Then came a day that was mostly tooling.

**The plugin installed, but its tools didn't appear.** Installing a plugin
mid-session doesn't make everything in it show up. The agent searched for the
planner tool three ways and found nothing, then pivoted to the plugin's planner
*skill*, which turned out to wrap the Stripe CLI instead.

**"Reload plugins" is not "restart MCP."** `/reload-plugins` reported success and
the tool still didn't appear. A later reload finally explained it in one line:
*Plugin MCP server changes take effect in your next session.* An MCP server's
tools are fixed when a session starts. I lost a few rounds learning that. The fix
is to start a new session.

**"Authorized" and "authenticated" are different words.** I said I'd authorized
Stripe, but `claude mcp list` showed "Needs authentication." The agent can't run
an OAuth sign-in for you, and that's the right design. It kept pointing me back to
`/mcp` instead of trying clever workarounds.

**The CLI route was also blocked.** The agent asked before installing the Stripe
CLI, as the planner skill requires. The CLI installed in seconds and the planner
ran, then stopped with *"you have not configured API keys yet."* Two paths to the
same planner, both waiting on credentials.

**Where secrets go.** The agent set ground rules worth copying:

- Don't paste a key into chat. A transcript is a bad place for a credential.
- Use restricted, test-mode keys while building.
- Add a new key-based MCP server beside the OAuth one instead of editing it.
- The site's own keys belong in the git-ignored `.env`, never the repo.

(I loosened the first rule later, for one reason: once I was working purely in
the sandbox, I handed over throwaway test keys. The live keys I always put on the
server myself.)

**Connected, but invisible.** After adding the key, `claude mcp list` said
"Connected," but the running session still couldn't see the tool. Same root cause
as before: the session had started before the server existed. A fresh session
fixed it.

## Part two: from plan to real money

### The plan

With the restart done, the planner worked. I gave it the real context: a personal
site, donations, one-time plus monthly, donors who don't sign in, a strict CSP,
and no Composer. It recommended Stripe-hosted Checkout, where the donor goes to a
Stripe page and returns. That suits a strict CSP, because no card field ever
loads on my pages.

Accepting the plan failed the first time ("you can only select one Checkout
Studio node"), so I dropped one option. The plan came with a checklist of
production habits that shaped everything after: save your own record *before*
calling Stripe, send idempotency keys so a retry can't charge twice, verify
webhook signatures, fetch objects fresh instead of trusting the payload, and make
status changes safe to repeat.

It also flagged one honest limit: Stripe's Customer Portal, where a subscriber
cancels, expects a signed-in customer, and my donors are anonymous. The workaround
is the portal link in Stripe's receipt emails.

### A CSP puzzle

My CSP includes `form-action 'self'`. A form that posts to my server, which then
redirects to Stripe, is blocked by the browser. The fix is a few lines of
JavaScript: the page posts JSON, the server answers with the Stripe URL, and the
script navigates there. Without JavaScript there's a plain "Continue to Stripe"
link, so it still works with one extra click.

### Designing for the failure cases first

The interesting part of a payment feature is everything that isn't the happy path.

- **The donation is saved before Stripe is called.** A refresh or double-click
  resumes the same donation instead of making a second one.
- **The amount comes from the saved record**, never from the browser again, so the
  page can't be tampered with to change a price.
- **The webhook can't be wrong twice.** It verifies Stripe's signature, re-reads
  the object from Stripe, and applies the change once; a replayed event does
  nothing.
- **The thank-you page also asks Stripe**, so a donor who arrives before the
  webhook still sees the right answer.
- A small hourly cap on starting checkouts, so the endpoint can't be used to spam
  Stripe.

It's all dependency-free: a tiny curl client with a fake Stripe for the tests,
which run with plain `php`. The tests caught two embarrassing bugs straight away.
A function declared to return `bool` actually returned an array, and a test
helper used PHP's `+` to merge arrays, which keeps the *left* side, so my
overrides were silently ignored and a test passed for the wrong reason.

### A surprise from the sandbox

My first real call failed with an error about a missing product tax code. I hadn't
asked for anything tax-related. The sandbox account has a feature called Managed
Payments on by default, which expects tax codes for digital goods. Donations don't
need it, so the fix was one line: turn it off per Checkout Session. Your account
defaults are part of your integration, and a new sandbox isn't neutral.

### Testing a webhook against my own laptop

Stripe's CLI can forward events to `localhost` and print a signing secret. Claude
ran it and saved the secret to the local `.env` without printing it. In the
browser pane I pressed the Donate button and watched it land on Stripe's hosted
page, which proved the CSP workaround. I never typed a card number into it.

### Going to the real server

**The host-key warning.** The agent's first SSH attempt hit *host key has
changed*. It stopped instead of disabling the check, because that warning is what
a man-in-the-middle looks like. I never found out why it appeared; my SSH config
had several entries and the agent had picked one that looked right. I gave it the
address I actually use and it worked first time. Good behaviour from the agent,
and a reminder to keep your SSH config tidy.

**The invisible secret.** I asked for the webhook endpoint to be created through
the Stripe MCP. It was, but the tool deliberately hides the signing secret in its
response. So the agent deleted the endpoint and recreated it with the CLI, which
prints the secret once, and piped it straight into the server's `.env`. No key or
secret ever appeared in chat.

**The stalled redirect.** My first sandbox payment on the live server stalled on
Stripe's page. The button went green and nothing redirected. The server log told
the real story: the payment was `paid`, the webhook had returned 200, and the
return address was correct. My best guess is that I closed the tab a moment too
early, since the second try redirected fine. Logs beat guessing.

### Receipts

Stripe's page said a receipt would be emailed, but none arrived. In test mode
Stripe doesn't send receipts automatically. In live mode it only sends one if the
"Successful payments" email setting is on, which isn't exposed in the API, so even
the MCP connection couldn't check it. That setting was my job in the Dashboard,
along with the customer-service phone number on the receipt. My thank-you page
also promised "Stripe is emailing you a receipt," so I made it say, in test mode
only, that receipts aren't sent. Small honesty fixes make a page feel trustworthy.

### Live keys, and my own bug

For live mode I used a restricted key (`rk_live_...`, not `sk_live_...`). Stripe
has been merging the two ideas into one "secret key," and a restricted key works
in the same place as long as it can write Checkout Sessions and read
subscriptions. When the first check returned 401 "Invalid API Key," we spent a
round assuming I'd pasted the wrong one.

I hadn't. The agent's own check script was deleting characters from the key before
sending it, due to a quoting mistake with `tr`. The key was fine; the checking tool
was broken. When a credential "fails," test the test.

### The real bug live mode found: thin events

My first live donation completed and the webhook returned 200. But looking closer,
the donation completed one second *after* the webhook, not because of it. The
thank-you page's own check had finished the job.

The live endpoint had been created with Stripe's newer **thin event** style. Those
events are named `v1.checkout.session.completed` and carry only an object id, not
the full payload my tests used. My handler recorded the event and then found
nothing it recognised to act on. If the donor had closed the tab at that moment,
the money would have been taken and my database would have said "pending" forever.

The fix was a few lines and a test, and the next live payment completed straight
from the webhook. The design's fallback (the thank-you page check) is why the bug
was silent instead of painful. If you use Stripe's event destinations, pick the
payload style on purpose and test against a real event of that style.

### Polish, and a currency change

- A thank-you **OK button** returns the donor to the page they were on before they
  opened the form. It only ever redirects within the site.
- The small label above "Thank you!" also said "Thank you," so it became
  "Confirmation."
- Partway through I realised the form charged **US** dollars and it should be
  **Canadian**. It was one constant, a label and some tests. The first live
  payment stayed recorded as USD, which is correct, because that's what it was.

## What I'd tell someone else attempting this

- **Budget a session for tooling.** Connecting an agent to Stripe took longer than
  the integration code. Restart the session after changing MCP servers, and check
  `claude mcp list` rather than trusting "I authorized it."
- **Keep live credentials out of chat.** Use restricted keys, and put anything live
  on the server yourself.
- **Plan for failure before the button.** Save state first, use idempotency keys,
  make changes safe to repeat, and give the thank-you page its own way to confirm.
- **Test with the real event shape.** My fixtures matched the format I assumed.
  Stripe's live endpoint used another one.
- **Read your Stripe account defaults like config:** Managed Payments, receipt
  emails, payload style.
- **Let the agent refuse risky shortcuts.** It declined to bypass the SSH warning
  and kept secrets out of chat.
- **When a check fails, suspect the check.**
- **After every real test, read the logs.** Commit, push, pull on the server, then
  look at the database and the access log. Green tests didn't tell me about the thin
  events. The live log did.

## Where it ended up

One page, `/donate`, with one-time and monthly gifts in Canadian dollars, hosted by
Stripe, confirmed by a verified webhook with a fallback if the webhook is late. It's
a self-contained module with its own SQLite file and tests, and it fits the site's
rules. Honest loose ends: I still haven't tried a monthly gift in live mode, and
there's no admin page yet for viewing donations.
