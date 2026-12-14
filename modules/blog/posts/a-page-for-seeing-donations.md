---
title: A page for seeing who gave what (without knowing who)
date: 2026-12-14
tags: [meta, site, stripe, admin]
summary: The donations feature had one loose end, no way to see donations without opening Stripe. Now there's a small read-only page in my admin portal, and building it was mostly a lesson in deciding what not to add.
---

## The loose end

Yesterday's post on [taking payments from my phone](/blog/taking-payments-from-my-phone) ended with an honest list of loose ends, and one of them was simple: there was no admin page for viewing donations. If I wanted to know whether anyone had given anything, I had to open the Stripe Dashboard.

That's fine, but my site already knows about every donation. It saves a record before Stripe is ever called, and the webhook updates it when the payment completes. The data was sitting there. I just couldn't see it from my own admin portal, which is where I already look at visitor stats and feedback.

So I asked Claude for a donations page. It's live now, and it's small on purpose.

## What the page shows

Four tiles across the top, then a table.

- **Received:** the total of completed donations, with how many there were.
- **Active monthly gifts:** how many monthly donors are still giving, and what that adds up to per month.
- **Pending:** donations someone started but hasn't paid for (yet). Most of these are people who opened Stripe's page and changed their mind, which is completely allowed.
- **Expired or failed:** attempts that never turned into a charge.

Below that is a table of the newest donations: when it started, the amount, one-time or monthly, the status, and for a monthly gift, what Stripe says about the subscription. Two dropdowns filter it by status and by type. That's the whole page.

## What it deliberately doesn't do

The more interesting decisions were the things it leaves out.

**It's read-only.** There's no refund button, no cancel button, no delete. A line at the top of the table says it plainly: Stripe is the record of truth, and refunds and cancellations happen in the Stripe Dashboard. My table is a convenient copy of what happened, not the place where money moves. If I built a refund button I'd be building a second, worse version of something Stripe already does well, and adding a way for a mistake on my end to touch real money. No thanks.

**It doesn't know who anyone is.** Donors don't sign in, and the site never stored names or email addresses in the first place. Stripe holds those, along with the card details. So the page can tell me that someone gave $10 a month starting on a Sunday afternoon, and nothing about who they were. I like that. It means there's nothing on my server worth stealing about the people who were kind enough to give.

**It's for one person.** The admin portal already has roles, and this page is limited to the owner role. It's financial data, so I didn't want it open to anyone I might give admin access to for other reasons later, like editing posts.

## The one bug that was waiting to happen: currencies

Partway through the Stripe work I switched the donate form from US to Canadian dollars. The first live donation was recorded in USD, correctly, because that's what it was.

That one record is exactly the kind of thing that breaks a naive total. Add up the amount column and you get a number that's neither USD nor CAD, it's just wrong. So the totals are kept per currency. The "Received" tile shows one line per currency, so the USD gift and the CAD ones sit side by side, and a third currency would simply get a third line. Money only gets added to money in the same currency.

The tests cover this directly, with a mix of CAD and USD donations, along with the other things I'd hate to get wrong quietly: newest first, filters that combine, and a cancelled monthly gift dropping out of the "active" count.

## "Active" means what Stripe says

That last one deserves a sentence. A monthly gift counts as active only while Stripe says the subscription is active. A donor can cancel through the link in their receipt email without ever talking to me, and Stripe tells my site through the same webhook that confirms payments. The page doesn't guess based on when the last payment was. It trusts the source that actually knows.

## What I'd tell someone else

- **Your own copy is for reading.** When a payment provider holds the money, keep your admin views read-only and send the dangerous actions back to them.
- **Don't collect what you don't need to show.** A donations page works fine without donor details, and a database without them is a much smaller worry.
- **Never sum across currencies.** Even if you only take one today, you probably already have a record in another.

## Where it ended up

One read-only page in the admin portal with four numbers, a filterable table, and nothing that can move money. That's one loose end from yesterday's list tied off. The other, trying a monthly gift in live mode, is still on me.
