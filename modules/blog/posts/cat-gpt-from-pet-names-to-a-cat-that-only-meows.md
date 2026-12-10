---
title: Cat-GPT, from a pet name generator to a cat that only meows
date: 2026-12-09
tags: [cat-gpt, ai, project]
summary: A tutorial app I picked up in 2023 to make a chatbot that only meows, and what it turned into in three days of work this December.
---

[Cat-GPT](https://mycatgpt.com) did not start as Cat-GPT. It started in early 2022 as the sample app from OpenAI's quickstart tutorial, a little pet name generator built with Next.js and React. For about a year it sat there, mostly collecting small updates and dependency bumps from the upstream project.

## March 2023: a cat that only meows

In March 2023 I picked it back up. ChatGPT had just arrived and I wanted to see how far a simple idea could go: what if the chatbot only ever answered like a cat?

The first versions were rough. Within a few days I had a working text-message-style interface with a typing bubble, a paw icon, a loading animation and chat history. Android needed some persuading, because the typing box kept disappearing when a chat was empty. When OpenAI released its chat models I rewrote the request code to use them and moved the cat's personality into a proper system prompt. By the end of March I'd also started building a character picker.

Then the project sat quietly for a long time. In April 2024 I did some housekeeping, moving the secret out of the repo and into the host's settings, and left it at that.

## December 2026: the big rebuild

This month I came back to it with a very different set of tools. In roughly three days the app went from a single cat to something much bigger.

### New brain, new foundations

I moved the chat from OpenAI to Google's Gemini and removed the old package. I upgraded the whole app to current versions of Next.js and React, which also cleared out every known vulnerability.

### More characters

The cat got company: a dog, a pirate and a tech bro, picked from a sidebar. Then I let people make their own. You give a character a name, a description and, if you like, an image. There's a "generate description" button that asks the model to write one from the name alone.

### Memory

Chats are saved per character and are never trimmed. Older messages are quietly condensed into a running summary, so a character can remember a long conversation without sending the whole transcript every time. I also added emoji reactions, and sometimes the character reacts to you.

### Duets

Pick two characters and a topic, then watch them talk to each other. Each turn gets a randomly chosen stance, such as agreeing or pushing back, so the conversation doesn't settle into politeness. Duets can be saved and reopened.

### Accounts

Signed-out visitors keep everything in their browser. People who sign up get a username and password, and their characters, chats and duets follow them to any device. Passwords are hashed, sessions can be revoked, and the first time you sign in, whatever you had in the browser is copied into the account. There's no email, which also means no password recovery.

I did try an earlier version on a database and identity service, but it needed a paid plan, so I shelved it and rebuilt accounts on the host's built-in key-value storage.

### Voices

Characters can talk. Messages can be read aloud in a voice matched to the character, and a mic button lets you speak instead of type. People can also bring their own API keys. A Gemini key lifts the usage limits, and an ElevenLabs key lets a character have a designed or cloned voice. You can even record a short clip of your own to clone. If a voice service fails, the app falls back to the browser's built-in voice and tells you why.

### Public characters

Anyone signed in can make a character public. Other people can browse and search them and add them to their own duets.

### A landing page and real URLs

The last day's work gave every character a shareable address and the site a proper landing page, and it now lives at [mycatgpt.com](https://mycatgpt.com). I also added a feedback form that sends comments to the feedback system I built on this site, so the two projects talk to each other.

## How it works

Cat-GPT is a Next.js app on Netlify. The browser never talks to the AI directly. Every message goes to a small server route that adds the character's personality instructions, the recent conversation and the running summary, then calls Gemini and returns the reply. Because the API key lives only on the server, it never reaches the browser.

Since the app is public and talks to a paid API, much of the engineering is about not getting abused. A Cloudflare Turnstile check proves you're a person, and one pass lasts an hour so you aren't challenged on every message. Each visitor is rate-limited per minute and per hour. Message and history sizes are capped, and the logs record only lengths and counts, never what anyone typed.

Signed-in data lives in Netlify Blobs, a simple key-value store. Every record is namespaced by the verified user, only a fixed set of keys is allowed, and every value is validated and rebuilt field by field before it's saved. Saves are batched a moment after you stop typing. Account and data-access tests run against a temporary folder instead of the real store.

## Where it stands

What began as a tutorial's pet name generator is now a small platform for talking to personalities: ones I wrote, ones you write and ones other people publish. It has memory, voices, duets and accounts. It's still, at heart, a cat that only meows.

You can try it at [mycatgpt.com](https://mycatgpt.com), and it's listed with my other work on the [projects page](/projects).
