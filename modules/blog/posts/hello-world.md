---
title: Hello, world
date: 2026-11-02
tags: [meta, site]
summary: Why this site exists, and how the blog behind it works.
---

Welcome. This is the first post on the new blog, and mostly a test that **everything works**: the list page, the post page, tags, and the Markdown pipeline.

## Why a blog

I build small things, and I forget how I built them. Writing it down fixes that. Posts here are plain `.md` files in a folder, which means:

- they are easy to write in any editor,
- they live in git alongside the code,
- and a CMS can edit the same files later.

## How it works

A post is a Markdown file with a short header, called *front matter*:

```markdown
---
title: Hello, world
date: 2026-11-02
tags: [meta, site]
---
Body goes here.
```

The filename becomes the URL, so `hello-world.md` is served at `/blog/hello-world`.

> Keep it simple. A folder of text files is hard to beat.

That's it. More soon.
