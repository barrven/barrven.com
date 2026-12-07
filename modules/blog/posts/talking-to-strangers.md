---
title: My website learned to talk to strangers
date: 2026-12-05
tags: [meta, site, lessons]
summary: Twenty-six commits in three days, read back in order. Thursday was for friends, Friday was for strangers, and Saturday was a seven-line fix from my phone.
---

I committed my last post just before 2am on Thursday. Since then I've made 26 commits to this site: 79 files, about 6,700 new lines. None of it was planned as a story. Reading the log back in order, though, it has a shape I didn't notice while I was in it.

Thursday was about building things for my friends. Friday was about letting strangers in, and then spending most of the day putting locks on the doors. Saturday was one small fix, made from my phone.

## Thursday: things for friends

### A showdown for the S tier

The [tier list maker](/tierlist) is good at sorting things into S, A, B and so on. It's bad at the argument that comes after. Everyone agrees on what belongs in S tier, but which one is *the best*?

So now there's a **Final Showdown**. The list owner opens a room over the S tier and shares a room code, or a QR code on the host's screen. Friends join without signing up, drag the items into their own order, and submit. Scoring is a Borda count: with five items, your first pick gets five points, your second gets four, and so on down to one. Ties go to whichever item got more first-place votes.

Two things came out of building it.

**"Everyone has voted" only means something if "everyone" stops changing.** The showdown closed itself as soon as every voter in the room had submitted. That works until the first person joins and submits straight away. Now the room has one voter, and one out of one have voted. Done, results posted, nobody else got a turn.

The fix was a lobby. People can join but not rank until the host presses **Start voting**. After that nobody new can join, so "everyone" is a fixed list and "everyone has voted" finally has a real answer. The check also has to live inside the database, in the same statement as the join, so a join and a start can't slip past each other:

```sql
INSERT INTO showdown_voters (showdown_id, voter_name)
SELECT ?, ?
WHERE EXISTS (
    SELECT 1 FROM showdowns
    WHERE showdown_id = ? AND status = 'open' AND voting_started = 0
);
```

If no row goes in, voting has already started and the join is refused. The feature and its fix landed fifty minutes apart.

**Constraints make you build things you'd normally import.** This site has a rule against pulling libraries from CDNs: anything it needs gets copied into the repo. A QR code library is normally a one-line import, so instead the site now has its own small encoder, a few hundred lines with no dependencies. More work than an import, but it's one less piece of somebody else's code running on the page.

### Two tabs, one list

If you had a list open on your laptop and your phone, the two drifted apart. The usual answer is WebSockets, which needs a server process that stays running. This site doesn't have one. It's plain PHP, answering one request at a time.

So the editor polls every few seconds instead. The server hashes everything the editor shows (the list name, the items and their tiers) into a fingerprint, and the browser sends back the last fingerprint it saw. If nothing changed, the reply is a tiny "unchanged" and nothing else. Polling also pauses while the tab is hidden or while you're dragging something.

The part I like is that the fingerprint is worked out from the data, not stored. A stored version number has to be bumped by every piece of code that changes a list, and sooner or later one of them forgets. A hash of the rows can't forget.

### Three resumes, one set of facts

I'm an IT generalist, an automations developer and a professional trombonist. One resume trying to be all three reads as none of them. So the [resume page](/resume) now has three tabs, [IT support](/resume/it-support), [Developer](/resume/developer) and [Music](/resume/music), each with its own URL so I can send the right one.

They aren't three copies, though. Every skill and job is stored once and tagged with the resumes it belongs to. Fix a date in one place and all three are right.

### And a small one

The [quiz](/quiz) builds questions from lesson transcripts, and some transcripts broke it. They were saved as Windows-1252, the old Windows text encoding, curly quotes and dashes included. Those bytes aren't valid UTF-8, and PHP's `json_encode` refuses them, so the request to the model never got built. The fix is one small function that converts anything that isn't already UTF-8.

Text is never just text.

## Friday: opening the door

At 11:08 on Friday the home page got a **Contact me** form. At 11:20 it got a bot check.

Twelve minutes. A form that sends me email is the first thing on this site that lets a stranger make something happen outside their own browser. Until then, the worst a visitor could do was look at things. That set the tone for the rest of the day. Here's the thread through it:

| Time  | What landed |
|-------|-------------|
| 11:08 | Contact form on the home page |
| 11:20 | Bot check on the contact form |
| 11:58 | Contact me in the nav on every page |
| 13:12 | Tier list accounts get passwords, email resets and bot checks |
| 19:39 | Sending email moves into the core |
| 22:40 | A private admin area with two-factor sign-in |

Every feature that let people *do* something needed a second feature that stopped the wrong people from doing it. Thursday's commits were mostly features. Friday's were mostly locks.

### The second caller

By mid-afternoon two things sent email: the contact form and the password reset. The email code still lived inside the home page module, because that's where it was first needed, and both features read the mail settings for themselves.

So it moved into the core as one small mailer, and both features just ask it to send. That was the first pull request this repo has ever had, and it changed no behaviour at all. I think that's the right moment to pull something out. Not when the first feature needs it, because you don't know its shape yet, but when the second one does.

### The best sign-up form is no sign-up form

Last thing on Friday was a private admin area. The most important decision there was a feature I left out: there's no way to create an admin account from the website. No sign-up page, no invite link. A form that doesn't exist can't be abused.

The other idea that kept coming back all day was **failing closed**. Every admin page checks who you are before it does anything else, and if anything about that check is off, you're out. The bot checks work the same way: if one can't run, the form refuses instead of waving the message through. When something breaks, I'd rather a real visitor sees an error than a fake one gets in.

### A fourteen-minute detour

In the middle of all this I gave the blog more colour: gradient titles, cyan and purple accents, tinted tables. Fourteen minutes later I took most of it out again. White titles, one accent on the tags, and I kept the gradient underline on headings.

My first instinct when something looks plain is to decorate it. The second look usually removes half of what the first one added.

## Friday night: the map was wrong

The last commit on Friday fixed my notes, not my code. The project's docs described a server setup that wasn't the real one anymore.

Stale docs are wrong quietly. Nothing complains until someone follows them, and then everything built on them starts from the wrong place.

I build most of this site with an AI pair now, and that changes docs in two ways. It reads the project's notes at the start of every session, so they're its map of the project, and a wrong map matters more than it used to. But it also makes keeping them right far easier. Updating the docs is part of the same change as the code, not a separate chore I'd get to eventually. Wrong docs are a bug now, and a cheap one to fix.

## Saturday: seven lines from my phone

This morning I noticed that on my phone, page text showed through the menu bar and the drop-down menu. Both were slightly see-through, the frosted-glass look that's everywhere right now.

The first fix made them solid everywhere. Then I realised I liked the glass on desktop. On a wide screen the header is a thin strip and the dropdown is small, so the blur reads as depth. On a phone the menu covers half the screen and you end up reading text through text. So the final change only applies to small screens: seven lines of CSS.

The lesson was in my request, not the CSS. I said *what* to change but not *where*. Scope is part of the spec.

## When commits get cheap

Working with AI massively speeds up how fast commits land. Any one of the features above could have been a weekend project on its own. That's the main reason three days left this much to write about.

It also moves where the hard part is. When writing the code stops being the slow step, the slow step becomes deciding: what to build, what it should refuse to do, and saying it clearly enough. The menu fix is a tiny example. The CSS took seconds. The extra round trip came from one missing word in my request.

And at this pace, I can't keep the *why* in my head. Commit messages and docs are where it lives now.

## What the log taught me

- **"Done" needs a fixed list.** If the group can still change, "everyone's finished" is a guess.
- **Compute what you'd otherwise have to remember.** A hash of the data can't fall out of date.
- **Extract on the second caller**, not the first.
- **Every door you open for strangers needs a lock.** The cheapest lock is not building the door.
- **Fail closed.** When something breaks, it should keep people out, not let them in.
- **Stale docs are a bug**, and with AI they're a cheap one to fix.
- **When code gets fast, clarity is the bottleneck.** Say what you want, and where.
- **Write commit messages that say why.** This whole post came from reading them back. If they'd all said "wording change", there'd have been nothing to write about.
