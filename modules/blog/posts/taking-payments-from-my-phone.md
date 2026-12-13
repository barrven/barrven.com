---
title: Taking payments on a no-framework PHP site, from my phone on a Saturday
date: 2026-12-13
tags: [meta, site, stripe, lessons]
summary: I added Stripe donations to this site from my phone while my daughter slept. Along the way: an agent that couldn't see its tools, a webhook that returned 200 and did nothing, and a bug in my own key check.
---

## Why, and how it actually got done

I've always wanted to try adding payments. So of course the perfect day to work on it was a Saturday, sitting on the couch on my phone while my daughter slept upstairs. I set the whole thing up from mobile only, in between housework.

Claude did the integration work. I did the Stripe side: the account, the API keys and their permissions, and the settings that make sure donors get emailed receipts. I also set up a separate phone number to appear on the receipt for customer service, because I didn't want my own number printed on every receipt.

I really liked how agent-friendly Stripe has made it. There's an easy way to copy and paste setup instructions straight into an agent chat, and a sandbox comes included for testing, so nothing I did while learning could touch real money.

The goal was donations: one-time or monthly gifts, no sign-in needed.

## Part one: getting an agent connected

Stripe suggests a copy-and-paste prompt for coding agents: install the Stripe plugin, connect its MCP server, and use its `stripe_implementation_planner` tool to produce a plan *before* any code. A good instinct, and the part that fought back.

**The plugin installed, but its tools didn't appear.** Installing a plugin mid-session doesn't make everything in it show up. The agent searched three ways, then pivoted to the plugin's planner *skill*, which wraps the Stripe CLI instead.

**"Reload plugins" is not "restart MCP."** `/reload-plugins` reported success and the tool still didn't appear. A later reload explained it in one line: *Plugin MCP server changes take effect in your next session.* An MCP server's tools are fixed when a session starts. The fix is a new session.

**"Authorized" and "authenticated" are different words.** I said I'd authorized Stripe, but `claude mcp list` showed "Needs authentication." The agent can't run an OAuth sign-in for you, which is the right design.

**The CLI route was blocked too.** The agent asked before installing the Stripe CLI, as the planner skill requires. The planner then stopped with *"you have not configured API keys yet."* Two paths to the same planner, both waiting on credentials.

**Where secrets go.** The agent's ground rules are worth copying: don't paste keys into chat, use restricted test-mode keys while building, and keep the site's own keys in a git-ignored `.env`. (I loosened the first rule once I was working purely in the sandbox and handed over throwaway test keys. The live keys I always put on the server myself.)

**Connected, but invisible.** After I added a key, `claude mcp list` said "Connected," but the running session still couldn't see the tool. Same cause as before: the session started before the server existed. A fresh session fixed it.

## Part two: from plan to real money

### The plan

With the restart done, the planner worked. I gave it the real context: donations, one-time plus monthly, anonymous donors, a strict Content Security Policy, and no Composer. It recommended Stripe-hosted Checkout, where the donor goes to a Stripe page and returns, so no card field ever loads on my pages. Its checklist shaped everything after: save your own record *before* calling Stripe, make retries unable to charge twice, verify webhook signatures, and re-read objects from Stripe instead of trusting the payload.

It also flagged one honest limit: Stripe's Customer Portal, where a subscriber cancels, expects a signed-in customer. My donors are anonymous, so the workaround is the portal link in Stripe's receipt emails.

### A CSP puzzle

My CSP includes `form-action 'self'`, so a form that redirects to Stripe is blocked by the browser. The fix is a few lines of JavaScript: the page posts JSON, the server answers with the Stripe URL, and the script navigates there. Without JavaScript there's a plain "Continue to Stripe" link.

### Designing for the failure cases first

The interesting part of a payment feature is everything that isn't the happy path:

- **The donation is saved before Stripe is called**, so a refresh or double-click resumes the same donation instead of making a second one.
- **The amount comes from that saved record**, never from the browser again.
- **The webhook can't be wrong twice.** It verifies Stripe's signature, re-reads the object, and applies the change once. A replayed event does nothing.
- **The thank-you page also asks Stripe**, so a donor who arrives before the webhook still sees the right answer.

It's dependency-free, with a fake Stripe for the tests. The tests caught two embarrassing bugs straight away: a function declared to return `bool` that returned an array, and a test helper whose array merge kept the wrong side, so a test passed for the wrong reason.

### A surprise from the sandbox

My first real call failed with an error about a missing product tax code. I hadn't asked for anything tax-related. The sandbox has a feature called Managed Payments on by default, which expects tax codes for digital goods. Donations don't need it, so the fix was one line to turn it off.

### Going to the real server

**The host-key warning.** The agent's first SSH attempt hit *host key has changed*. It stopped instead of disabling the check, because that warning is what a man-in-the-middle looks like. I never found out why; the address I actually use worked first time.

**The invisible secret.** I asked for the webhook endpoint to be created through the Stripe MCP, but the tool deliberately hides the signing secret. So the agent deleted the endpoint, recreated it with the CLI, which prints the secret once, and piped it straight into the server's `.env`. No secret ever appeared in chat.

**The stalled redirect.** My first sandbox payment on the live server stalled on Stripe's page: the button went green and nothing redirected. The log showed the payment was paid, the webhook had returned 200, and the return address was correct. I probably closed the tab a moment too early, since the second try redirected fine.

### Receipts

Stripe's page said a receipt would be emailed, but none arrived. In test mode Stripe doesn't send receipts. In live mode it only does if the "Successful payments" email setting is on, which isn't exposed in the API, so even the MCP connection couldn't check it. That was my job in the Dashboard. My thank-you page also promised a receipt, so in test mode it now says receipts aren't sent.

### Live keys, and my own bug

For live mode I used a restricted key (`rk_live_...`, not `sk_live_...`), which works as long as it can write Checkout Sessions and read subscriptions. When the first check returned 401 "Invalid API Key," we spent a round assuming I'd pasted the wrong one.

I hadn't. The agent's own check script was deleting characters from the key before sending it, because of a quoting mistake with `tr`. The key was fine; the checking tool was broken. When a credential "fails," test the test.

### The real bug live mode found: thin events

My first live donation completed and the webhook returned 200. But the donation had completed one second *after* the webhook, not because of it. The thank-you page's own check had finished the job.

The live endpoint used Stripe's newer **thin event** style: events named `v1.checkout.session.completed` that carry only an object id, not the full payload my tests used. My handler recorded the event and found nothing it recognised to act on. If the donor had closed the tab at that moment, the money would have been taken and my database would have said "pending" forever.

The fix was a few lines and a test, and the next live payment completed straight from the webhook. The thank-you page fallback is why the bug was silent instead of painful.

### Polish, and a currency change

A thank-you **OK button** now returns the donor to the page they came from. Partway through I also realised the form charged **US** dollars when it should be **Canadian**. It was one constant, a label and some tests. The first live payment stayed recorded as USD, which is correct, because that's what it was.

## What I'd tell someone else attempting this

- **Budget a session for tooling.** Connecting an agent to Stripe took longer than the integration code. Restart the session after changing MCP servers, and check `claude mcp list` rather than trusting "I authorized it."
- **Keep live credentials out of chat.** Use restricted keys, and put anything live on the server yourself.
- **Plan for failure before the button.** Save state first, make retries safe, and give the thank-you page its own way to confirm.
- **Test with the real event shape.** My fixtures matched the format I assumed. Stripe's live endpoint used another one.
- **Read your Stripe account defaults like config:** Managed Payments, receipt emails, payload style.
- **After every real test, read the logs.** Green tests didn't tell me about the thin events. The live log did.

## Where it ended up

One page, `/donate`, with one-time and monthly gifts in Canadian dollars, hosted by Stripe and confirmed by a verified webhook, with a fallback if the webhook is late. Honest loose ends: I still haven't tried a monthly gift in live mode, and there's no admin page yet for viewing donations.
