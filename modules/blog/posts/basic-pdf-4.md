---
title: Basic PDF 4.0, the release where "basic" got a little less basic
date: 2026-12-20
tags: [pdf, tools, release]
summary: Two weeks after announcing Basic PDF, version 4.0 reads scanned pages, edits a page's existing text, opens password-protected files, keeps signatures valid when you fill in a signed form, and formats form fields the way Acrobat does. All of it still runs offline.
---

When I [announced Basic PDF](/blog/announcing-basicpdf) two weeks ago, the pitch was a PDF editor that stays in its lane: open a file, move some pages around, mark it up, fill in a form, sign it. No upsell.

But some everyday PDFs don't fit in that lane. A scanned page you can't search. A typo in a document someone sent you. A form that's locked with a password. A signed form that the old version would quietly break. None of those are fancy features. They're the things that make you go back to Acrobat, which is exactly what I was trying to stop doing.

So 4.0 is a big release, but every feature in it is still on the "things I actually do with PDFs" list. Grab it from the [releases page](https://github.com/barrven/Basic-PDF/releases).

## Scanned pages you can search

**Edit > Recognize Text (OCR)** turns image-only pages into pages you can select, search, copy and highlight. The recognized text is saved into the PDF as invisible text sitting under the image, the same way a scanner's own OCR does it, so the file works in any reader afterwards.

It runs entirely on your computer. The OCR engine is [Tesseract](https://github.com/tesseract-ocr/tesseract), through tesseract.js, running in a web worker with the English model bundled in the installer. No page image ever leaves the machine. For a PDF editor that's the whole point: the documents people scan are their tax returns and their leases.

A few details I like:

- **Pages that already have text are left alone**, so a page can never end up with two text layers on top of each other.
- **It plugs into everything that already worked on text.** The recognized lines are handed to the rest of the app in the same shape as real text from the PDF, so find, highlight and redaction work on scans without any changes to those features.
- **It's cancellable**, and cancelling keeps the pages it already did.
- **It tells you.** If the first few pages of a file you open have no text, a notice points you at the menu item.

The cost is about 7 MB on the installer, mostly the engine and the English model. That felt worth it.

## Editing the text that's already there

**Markup ribbon > Edit text.** Click a line of text on the page, retype it, and press Enter. It works on OCR'd scans too.

The easy way to build this would have been to paint a white box over the old line and write the new text on top. It looks right on screen. It's also a lie: the old text is still in the file, and anyone who copies the line, or searches the document, gets the original back.

So Basic PDF actually removes the original characters from the page. Under the hood it reads the page's content stream, follows where each character is drawn, and takes out just the ones on the edited line. Each removed character is replaced by a gap of exactly its width, so the rest of the line doesn't move. Everything else on the page is copied byte for byte. Then the new text is drawn in the closest standard font, at the same size and colour.

There are honest limits. Where the original can't be removed (a scan, or some unusual embedded fonts), it falls back to covering the line with its background colour. Edits are one line at a time, and only Latin characters for now.

## Password-protected PDFs

Files protected with a password now open after a prompt. That covers the common kinds of PDF encryption (RC4 40 and 128-bit, AES-128 and AES-256). A file that only has an owner password, the kind that restricts printing or copying, opens without asking.

When you save, the file is encrypted again with the same passwords and restrictions. And the author's permissions are respected: if a file says no printing or no copying text, Basic PDF won't do it, unless you opened it with the owner password.

## Signatures that stay valid

This one fixes the limitation I was least happy with in the announcement: *saving a PDF that's already digitally signed removes that signature.*

Basic PDF 4.0 checks the existing signatures when a file opens: whether the document's bytes still match, whether the signer's signature is good, and on Windows, whether the certificate chain is trusted. A banner sums it up, and **File > Signatures and Security…** lists each signature with the signer, time, reason and whether anything changed after it was signed.

More importantly, filling in a signed form no longer breaks it. If your only changes are form entries and at most one new signature, Basic PDF appends the save to the end of the original file instead of rebuilding it. That's how PDF signatures are designed to work: the bytes someone signed stay exactly as they were, and everything after them is a later revision. If you make any other kind of edit to a signed file, it asks first, and then clears the old signature fields cleanly instead of leaving broken signatures behind.

## Forms that behave like Acrobat

A lot of real forms are built in Acrobat, and their fields carry formatting rules: this is a date, this is currency, this is a phone number. Basic PDF used to ignore them. Now it follows them:

- **Dates** are corrected to the field's format when you leave it. Type `12/14/26`, `Dec 14 2026` or `2026-12-14` and you get whatever the form wants. Impossible dates are refused.
- **Numbers, currency and percentages** get the right decimals, separators, currency sign and negative style, and letters are refused as you type.
- **ZIP codes, phone numbers and custom masks** are applied.
- **Out-of-range values** are rejected with a message saying why, and the previous value comes back.
- **Required fields** are outlined in red while they're empty.
- **Calculated totals** now read currency and percentage fields correctly.

The important detail: none of this runs the PDF's JavaScript. Acrobat forms do their formatting with scripts, and running scripts from a document someone emailed you is how PDF readers get into trouble. Basic PDF recognises the standard Acrobat formatting functions by name and does the same thing itself. Nothing in the file gets to run.

## Fixes worth knowing about

Three bugs from 3.x, and one of them was serious:

- **Rotating a page now moves its markup with it.** Before, stamps, highlights, drawings and *redactions* stayed where they were while the page turned under them. A redaction box could end up over blank space, and the text it was meant to hide was saved in the clear. That's the worst kind of bug for a redaction tool, because it looks like it worked.
- **A redaction that can't be flattened no longer saves quietly.** The save now stops with an error naming the pages, because their text could still be pulled out of the file.
- **Edits made while a save was running are no longer marked as saved**, so closing the window afterwards prompts you like it should.

## Still not supported

In the spirit of the original post, here's what 4.0 doesn't do yet: timestamps and revocation checks on signatures, PDFs protected with a certificate instead of a password, changing or removing a password, editing more than one line at a time, and non-Latin characters in edited text. It's still a Windows installer only.

If any of those matter to you, or something in 4.0 doesn't behave, [open an issue](https://github.com/barrven/Basic-PDF/issues).
