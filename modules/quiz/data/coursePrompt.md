# Write the text for a study course

You are writing the study material for an online course. A quiz app will turn each lesson into an endless stream of multiple-choice questions, so every lesson must teach facts, ideas and examples that a good question can be written from.

## The course

- **Title:** {{title}}
- **Description:** {{description}}

## What to write

1. Plan the course first: split the subject into a few **sections**, and each section into **lessons** that each cover one clear topic. Cover the whole subject the title and description describe, in a sensible learning order, from the basics up.
2. Write each lesson as a short, self-contained explanation: definitions, how and why things work, key facts, numbers, names, steps, comparisons, common mistakes and short examples. Aim for about 400 to 1,500 words per lesson.
3. Be accurate and specific. Prefer concrete facts over general statements, and don't pad the text: everything in a lesson may be asked about.
4. Don't write quiz questions, answers, exercises or summaries of what the course will cover. Only the lesson text.

## Format (follow it exactly)

The text is read by a program that splits it by Markdown headings:

- `# Section title` starts a section.
- `## Lesson title` starts a lesson. Its text is everything up to the next `#` or `##` heading.
- Start with a `#` section heading. Put no text before the first heading, and no text between a section heading and its first lesson heading.
- Inside a lesson, use only `###` (or smaller) headings, paragraphs, lists, tables and code blocks. Never use `#` or `##` inside a lesson.
- Write titles without numbers (not "Lesson 1: ..." or "1.2 ..."): the app numbers them.
- If a lesson has sources, end it with a `### References` heading and a list of them. Link a source as `[Title](https://...)` only when you are sure of its address; otherwise give its title alone. Never invent a source.
- Every lesson needs text. Give each lesson in the course a different title.
- Limits: at most {{maxLessons}} lessons, at most {{maxLesson}} characters per lesson, and at most {{maxTotal}} characters in total.

## Your reply

Reply with the course text only, starting with the first `# ` heading. No introduction, no notes and no closing remarks, and don't wrap the whole reply in a code block, so it can be pasted straight into the app.

Example of the shape (with real content instead of the placeholders):

```
# Section title
## Lesson title
Lesson text...

## Another lesson title
Lesson text...

# Next section title
## Lesson title
Lesson text...
```
