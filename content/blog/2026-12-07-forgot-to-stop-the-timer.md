---
title: Forgot to stop the timer? Hourflint now makes it a two-second fix
description: New in Hourflint - one-click buttons to trim a run by 1 minute, 10 minutes or an hour, an automatic stop for timers left running, and a history view that remembers your range.
date: 2026-12-07
tags: updates, time tracking
---

Every time tracker has the same weak spot: the timer you forgot to stop. You head to lunch, close the laptop, or switch to a call, and an hour later your "15-minute email check" has become a 75-minute one.

Until now, fixing that in Hourflint meant opening the entry and retyping the end time. It worked, but it was enough friction that people often didn't bother, and their totals drifted. This update makes the fix almost effortless, and makes the mistake less likely to happen at all.

## Trim a run with one click

Expand any task in your history and each run now has three buttons next to it: **−1m**, **−10m** and **−1h**. Each click takes that much off the end of the run, and the task and category totals update straight away.

Ran 20 minutes over? Click −10m twice. A button greys out when a run is shorter than the amount it would remove, so you can't trim an entry down to nothing by accident. If you need an exact time, **Edit** is still right there.

## Timers stop themselves after 4 hours

A timer left running overnight is worse than one that ran 10 minutes long. It can quietly add a whole day to your week. So Hourflint now stops a running timer automatically once it reaches **4 hours**.

When that happens, you'll see a note the next time you open Hourflint. It tells you the timer was stopped and reminds you to trim off any time you weren't actually working. That's where the new buttons come in.

The limit is yours to change. In **Settings**, set *Auto-stop after* to any number of hours up to 24, or to **0** to turn it off. If your deep-work sessions regularly run past four hours, raise it. If you'd like a tighter safety net, lower it. The limit applies however you track: on the web, through the [JSON API](https://github.com/vibgyj/hourflint#json-api), or from an AI assistant over MCP.

## History opens on the last 24 hours, and remembers your choice

The dashboard history now opens on the **last 24 hours** instead of the last 7 days. For most people, today's work is what they want to check and correct, and a shorter list makes that faster.

If you prefer a different view, pick **7d** or **30d** once. Hourflint saves your choice to your account and uses it every time you come back, on any device.

## Fewer impossible entries

Hourflint now rejects entries that end in the future. Before, a typo in an end time, such as 9 PM instead of 9 AM, could create a run that hadn't finished yet. That left your totals looking wrong. Now you'll get a clear message instead, and can fix it before it's saved.

## Try it

These changes are live on [hourflint.com](/) now. If you self-host, pull the latest code from [GitHub](https://github.com/vibgyj/hourflint). The database updates itself on the first page load, so there's nothing to migrate by hand.

Have an idea for what to make easier next? [Open an issue](https://github.com/vibgyj/hourflint/issues). Small fixes like these usually start there.
