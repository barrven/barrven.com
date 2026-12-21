---
title: "Show me the code: apps you can audit with your own AI"
date: 2026-12-21
tags: [ideas, open-source, privacy, ai]
summary: An idea that started as a voice note about API keys. If every line of an app is public, anyone can ask their own AI assistant what it does with their data, and "we take your privacy seriously" becomes something you can check.
---

## How the idea came about

Like most of my ideas lately, this one didn't arrive tidy. I said it into my phone in one long stream while thinking about something else entirely: an app I want to build.

The app is a website where people build web apps by talking to it. That needs a language model, and I don't want to pay for everyone's usage, so the plan is for people to bring their own API key. Then the snag. Some people won't want to hand their key to my website, and honestly, I don't want to be holding everyone's keys either. The answer I landed on is that the key lives in the visitor's browser, the browser talks to the model provider directly, and my server never sees it.

Which raised the obvious question. *How would anyone know that?* "My server never sees your key" is exactly the kind of thing every app says, and you just have to believe it.

Unless you don't. That's where the voice note took a turn, from one specific app to a much bigger idea, and the rest of this post is that idea. I went from the big principle to a concrete example, then to a problem with the example, then to a fix for the problem, all in one breath. That's how I think out loud: start broad, grab a real case to see if it holds, and follow whatever snags. Half of what I said that day belongs in a different post. This half was clear enough to write down.

## The deal

Every app asks you to trust it. You hand over your data, you scroll past a privacy policy, and you hope the company does what it says.

I've been thinking about a different deal: make the whole thing open source, put every line in a public GitHub repo, and let people check for themselves.

What's new is who does the checking.

## Your AI as the auditor

"Open source means anyone can read the code" has always been a bit of a polite fiction. Most people can't read code, and the people who can don't have time to read someone else's whole project. So in practice, open source has meant "a few experts could look, if they felt like it."

That's changed. Anyone with an AI assistant can now point it at a public repo and ask plain questions:

- Where does my data go when I click save?
- Does this app send anything to a server I don't know about?
- Is my password stored as a hash, or in the clear?
- What would someone who broke into the server actually get?

You don't need to be a developer to ask those, and you don't need to trust me to get an answer. Your assistant reads the code and tells you. If I've done something careless, it can point at the line.

That makes "we take your privacy seriously" something you can test instead of something you have to believe.

## What it changes for me as the builder

If I know anyone can do that, I build differently. I can't hide a shortcut behind a closed repo. Every place I store something sensitive is a place someone might ask about, so I design to have less of it. The best answer to "what do you do with my data?" becomes "here's the code, and it never leaves your device," and I start looking for ways to make that true. The API key plan is exactly that: the safest key for me to hold is the one I never receive.

It also helps me. An AI reading my repo on someone else's behalf is a free code review, and if it finds something worrying, I'd rather hear about it.

## The catch

A public repo only proves what's in the repo. It doesn't prove the website you're using was built from it. If I published clean code and deployed something else, reading the repo wouldn't catch it.

There are ways to close that gap. The simplest is to host the site straight from the repo, so the files you're served are the files anyone can read. Beyond that, reproducible builds let anyone rebuild the app and check that they get exactly the same result I deployed. Without something like that, "it's open source" is still partly a promise.

## Starting with this site

This site is already halfway there. Its code is public at [barrven/barrven.com](https://github.com/barrven/barrven.com), and there's no build step: the server runs a checkout of that repo, and deploying is a `git pull`. That doesn't prove anything to you yet, since you can't see which commit my server is on. But it does mean you can ask your AI where your data goes when you sign up for an account or accept the cookie banner, and the answer it gives you is about the code that actually runs.

The principle I came away with is simple: build in the open, and assume someone's AI is reading over your shoulder. If the code can stand up to that, you've earned a little trust.
