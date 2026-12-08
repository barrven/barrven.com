---
title: A feedback box for my apps, and a tour of Claude's environment picker
date: 2026-12-08
tags: [meta, site, claude, lessons]
summary: I built a feedback API so my apps can phone home, learned why Claude could read one repo but not write to it, and got lost in a menu that lists the same server twice.
---

I've been wrapping my head around two things this week: how Claude's environments work, and how its GitHub integration decides what it's allowed to touch. The excuse was a small project. I wanted my apps to be able to send me feedback.

## The feedback API

I now have a few apps, [Basic PDF](/blog/announcing-basicpdf) among them, and no good way for anyone to tell me what's wrong with them. "Open an issue on GitHub" is fine if you're the kind of person who has a GitHub account. Most people who use a PDF editor are, understandably, not.

So this site now has an endpoint, `POST /api/feedback`, that takes feedback from other software. An app sends a product name, a version and a message, plus optionally the platform, which screens were open, a screenshot or a log file. Native apps and web apps use the same endpoint, and a second one, `GET /api/feedback/schema`, describes what it accepts, so I don't have to remember.

On my side there's a review page in the admin portal. Opening a message marks it as read. When five are sitting unread, the site emails me one reminder with a link and none of the feedback itself. It's a polite nudge, not a notification storm, and it only fires again once I've caught up. I've worked out that this is the software equivalent of a friend saying "you should probably check on that."

Screenshots and logs are deleted after 90 days. The written feedback stays until I delete it, and the privacy policy says so, because the moment the site collects something new, the policy has to follow.

Claude wrote most of it, in a session that could see this repo. The git log has the whole thing as two evenings of commits: the API and the admin review on Monday night, the keys on Tuesday morning.

## The one where Claude could read but not write

Basic PDF is a separate repo, and the feedback button has to live in the app itself. So I gave the session read access to it so Claude could see how the app was put together and write a matching client.

That worked. Writing to it did not, and for a while I was confused. Claude could clearly *see* the repository. It just couldn't push anything to it, and nothing about the error made it obvious why.

The answer was on the GitHub side. The Claude integration only gets the repositories you've explicitly granted it, and I had granted it enough to look but not enough to change. I went into GitHub, updated which repos Claude has access to, and the push went through. Both repos got their changes.

The lesson is boring and useful: if Claude can read something but not write to it, the permission is the first place to look, before the code and before your sanity.

## One key per app

An open endpoint that accepts messages from anybody is, as I discovered while reading my own design, an invitation. So each app gets its own API key.

Here's how it works:

1. I create a key for the app on barrven.com, in the admin portal.
2. The site shows it to me once. After that it only stores a hash, so even I can't read it back.
3. A key is tied to one product. A key made for Basic PDF can't send feedback pretending to be something else.
4. I copy the key into an environment variable on my machine before building the app, so it's baked into the build and never committed to the repo.
5. If a key ever leaks or an app goes away, I revoke it and that app stops working immediately.

One thing worth being honest about: this key isn't really a secret. It ships inside an app that people install, so a determined person could dig it out. It works better as a name tag with an off switch. It tells me which app a message came from, and if someone abuses it, I can cut off that one app without touching the others. That's why it lives in a build variable and not in source control, but nobody should lose sleep over it.

## Claude's environments: a field guide

The other thing I've been poking at is how Claude organizes where a session runs. As far as I can tell, there are four kinds: local, cloud, remote control and SSH. Each one makes sense on its own.

My site lives on a VPS, and I'd like to work on it where it actually lives, so I set that up as an SSH host. That bit is straightforward. Then I needed to create an *environment* that uses that host, which is also reasonable. A host is a machine; an environment is a configured place to do work on it.

The confusing part comes when you start a new session. The picker shows the environment and the SSH host, and both of them appear under "SSH connection". So I'm looking at two entries that are, in some sense, the same server, one raw and one set up, and the menu doesn't say which is which. It's the kind of menu where you hover for a moment and wonder which one you made.

I don't think this is a design failure so much as a design still being worked out. The pieces are all there, and the model underneath (machine, then environment, then session) is sensible. The interface just hasn't drawn the line between them yet. For now I'm treating the environment as the one to pick, since that's the one I went to the trouble of making.

## What I'd tell myself a week ago

- If a session can see a repo but can't push to it, check which repos you've granted the integration. It's a setting on GitHub, not a bug.
- A key shipped in an app is an identifier, not a secret. Design as if someone will read it.
- Give every app its own key. Cutting one off should never mean cutting everyone off.
- In the session picker, the host and the environment built on it can both show up under SSH connection. Take a second to check which is which.
