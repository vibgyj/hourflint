---
title: Hourflint no longer reloads the page every time you click
description: New in Hourflint - starting and stopping timers, fixing entries and changing report filters now happen in place, without a page reload. Plus a few API additions for developers.
date: 2026-12-10
tags: updates, time tracking
---

Until now, almost every click in Hourflint reloaded the whole page. Start a timer: reload. Trim ten minutes off an entry: reload, and a jump back to where you were. Switch the report from a week to a month: reload. Each one was quick, but they added up. The page flashed, your place in a long history could shift, and fixing several entries in a row felt slower than it should.

This update removes those reloads. The dashboard and the reports page now update in place, so the rest of the page stays where you left it.

## What feels different

On the **dashboard**:

- **Start, Stop and Resume** switch the timer straight away. A new task you just typed shows up in the suggestions and in the manual-entry list without a refresh.
- **Trimming a run** with −1m, −10m or −1h updates the totals and keeps you on the same entry, so you can click again if it ran over by 20 minutes.
- **Edit, Delete and Add manual entry** update your history in place, with a short confirmation. If something is wrong, such as an end time before the start, the message appears right there and nothing is lost.
- **Switching the history range** between 24h, 7d and 30d swaps the list without leaving the page, and Hourflint still remembers your choice.
- Tasks you expanded stay expanded after each change.

On the **reports page**, changing the range, the "Aggregate by" period, the start date or the task filter redraws the report straight away. The address in your browser keeps the current filters, so you can bookmark a view or reload the page and get the same report.

Nothing new to learn. The buttons are the same and do the same things. They just don't reload the page any more.

## Still works without JavaScript

The pages are still rendered on the server first. If JavaScript is turned off or fails to load, every button falls back to the old behaviour: it still works, just with a page reload.

## For developers: the web app now uses the public API

The smoother pages run on the same [JSON API](https://github.com/vibgyj/hourflint#json-api) that scripts, apps and the [MCP server](https://github.com/vibgyj/hourflint#mcp-server) use. Building the web app on it surfaced a few gaps, which are now filled for everyone:

- **`GET /api/v1/history`** returns the dashboard's rolling window (the last 24h, 7d or 30d) as category, task and entry totals, with each entry's full length and the part inside the window.
- **`GET /api/v1/me`** now includes your preferences, and **`PATCH /api/v1/me`** can change `history_range` and `auto_stop_minutes`.
- **`GET /api/v1/tasks`** and **`GET /api/v1/categories`** accept `?sort=recent`, which lists the most recently used first, the order the timer suggestions use.
- Entries in reports now include `duration_seconds` next to `seconds_in_range`.

Pages on your own Hourflint site can also call the API with the browser's sign-in, with no token needed. Requests other than `GET` must send the page's CSRF token in an `X-CSRF-Token` header. Bearer tokens work exactly as before.

## Self-hosting?

Pull the latest version from [GitHub](https://github.com/vibgyj/hourflint). There's no database migration and no configuration change. If you deploy by copying files, make sure the three new scripts in `public/assets/` go up too: `hourflint.js`, `dashboard.js` and `reports.js`. Without them, the pages simply keep reloading as before.

Questions or ideas? [Open an issue](https://github.com/vibgyj/hourflint/issues).
