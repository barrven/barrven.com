---
title: A tour of the Markdown features
date: 2026-11-09
updated: 2026-12-05
tags: [meta, markdown]
summary: Every piece of formatting the blog supports, in one post. Handy as a visual regression test for the styles.
---

This post exists to show off formatting. If something here looks wrong, the styles or the parser need work.

## Inline formatting

You can write **bold**, *italic*, ***both***, ~~strikethrough~~ and `inline code`. Escape characters with a backslash: \*not italic\*. Links look like [this one to the PHP manual](https://www.php.net/manual/en/ "PHP manual"), [a relative link](/projects), or a bare URL: https://example.com/a_b_c?x=1&y=2.

Two trailing spaces force a line break,  
like this.

### Snake_case_words are safe

Words_with_underscores don't turn italic, and 2 * 3 * 4 doesn't either.

## Lists

Unordered, with nesting:

- Fruit
  - Apples
  - Pears
- Vegetables
- Anything else

Ordered, starting somewhere other than one:

3. Third
4. Fourth
5. Fifth

A task list:

- [x] Write the parser
- [x] Write the styles
- [ ] Build the CMS

## Code

Fenced blocks that name a language are highlighted on the server. The colours follow what each name *is*: a function being defined, a class, a property, a table, a shell command.

```php
<?php

declare(strict_types=1);

function greet(string $name): string
{
    return "Hello, {$name}!"; // <b>not</b> interpreted as HTML
}
```

```js
const total = [1, 2, 3].reduce((a, b) => a + b, 0);
console.log(`total: ${total}`);
```

```sql
SELECT p.slug, count(*) AS views
FROM posts p
WHERE p.draft = 0 AND p.date >= :since -- published only
GROUP BY p.slug;
```

```css
.prose pre::before { content: attr(data-lang); color: var(--accent); }
```

```bash
for f in modules/blog/posts/*.md; do
    echo "checking $(basename "$f")" | tee -a check.log
done
```

```html
<a class="tag" href="/blog?tag=meta">meta &amp; site</a>
```

A block with no language, or one the highlighter doesn't know, stays plain:

```
just text, no colours
```

## Tables

| Module     | Storage | Notes              |
|:-----------|:-------:|-------------------:|
| tierlist   | SQLite  | per-user lists     |
| randomizer | files   | 426 MusicXML files |
| blog       | `.md`   | this very blog     |

## Quotes and rules

> Programs must be written for people to read, and only incidentally for machines to execute.
>
> — Abelson & Sussman

---

## Images

![A simple request-flow diagram](/assets/blog/sample-diagram.svg "Browser, front controller, module")

## Safety

Raw HTML is shown as text, never run: <script>alert('hi')</script>. Dangerous links such as [this one](javascript:alert(1)) are neutralised.
