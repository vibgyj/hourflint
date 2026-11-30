---
title: Introducing Hourflint, a simple open-source time tracker
description: Hourflint is a free, open-source time tracker built around one idea - starting, stopping and resuming work should take one click. Here is what it does and why.
date: 2026-11-29
tags: announcements, time tracking
---

Most time trackers ask for a lot before they give anything back: projects, clients, rates, tags, approvals. If you only want to know where your hours went, that setup is the reason you stop tracking after a week.

**Hourflint** takes the opposite approach. You type what you're working on and press start. That's it.

## What you can do with it

- **Start a timer in one step.** Type a category and a task. If they don't exist yet, Hourflint creates them as you start.
- **Stop and resume.** Your recent work stays one click away, so picking a task back up after lunch doesn't mean retyping it.
- **Fix mistakes.** Forgot to start the timer? Add or edit entries afterwards.
- **See where the time went.** Reports group your hours by category and task, over the last day, week or month, and split them into daily or weekly totals.
- **Sign in without a password.** You get a one-time code by email instead.

## Open source, MIT licensed

Hourflint is open source under the MIT license. The code is on [GitHub](https://github.com/vibgyj/hourflint). You can read it, change it, and run it on your own server. It's written in plain PHP with SQLite, so it runs almost anywhere, including inexpensive shared hosting.

If you'd rather not run anything yourself, you can use the hosted version at [hourflint.com](/). It's free.

## Built to stay small

Hourflint deliberately leaves things out. There are no invoices, no team approvals, no screenshots, and no activity monitoring. It's a tool for people who want an honest picture of their own time, not a surveillance system.

That doesn't mean it can't connect to other things. Hourflint has a [JSON API](https://github.com/vibgyj/hourflint#json-api), so you can start and stop timers from scripts, shortcuts, or your own tools.

## Try it

[Create a free account](/auth/register) and start your first timer. It takes about ten seconds. If something feels slow or confusing, [open an issue](https://github.com/vibgyj/hourflint/issues). That feedback shapes what we build next.
