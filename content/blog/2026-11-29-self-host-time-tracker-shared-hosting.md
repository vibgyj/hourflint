---
title: How to self-host a time tracker on cheap shared hosting
description: A step-by-step guide to running Hourflint, an open-source PHP and SQLite time tracker, on ordinary cPanel shared hosting, with no VPS or Docker required.
date: 2026-11-29
tags: self-hosting, guides
---

Most self-hosted apps assume you have a VPS, Docker, and an evening to spare. Hourflint doesn't. It's plain PHP 8.2 with an SQLite database file, so the shared hosting plan you may already pay for is enough.

This guide walks through a typical cPanel setup.

## What you need

- A hosting plan with **PHP 8.2 or newer** and the `pdo_sqlite` extension (most cPanel hosts have both).
- A domain or subdomain.
- An email address on that domain, so Hourflint can send sign-in codes.

## 1. Download the code

Grab the latest code from [GitHub](https://github.com/vibgyj/hourflint), using the green **Code** button and then **Download ZIP**.

## 2. Keep private files out of the web root

Only the `public/` folder should be reachable from the web. Everything else, including your database, stays outside it.

In cPanel's File Manager:

1. Create a folder **outside** `public_html`, for example `/home/you/hourflint-app`.
2. Upload `bin/`, `config/`, `content/`, `database/`, `src/` and `templates/` into it.
3. Upload the **contents** of `public/` (`index.php`, `.htaccess`, `bootstrap_resolver.php` and `assets/`) into your domain's document root.

## 3. Tell the public folder where the app lives

Set an environment variable named `HOURFLINT_ROOT` to the private folder, for example `/home/you/hourflint-app`. Many hosts let you do this in cPanel. Otherwise, add this line to `.htaccess` if your host allows it:

```
SetEnv HOURFLINT_ROOT /home/you/hourflint-app
```

## 4. Configure email and your URL

Copy `config/local.php.example` to `config/local.php` and set:

- `app.base_url` to your full address, for example `https://time.example.com/`.
- `mail.from_address` to an address on your own domain.

To keep sign-in codes out of spam folders, set up SPF and DKIM for your domain in cPanel under **Email Deliverability**.

## 5. Open it in your browser

Make sure the private folder's `var/` directory is writable, then visit your domain. Hourflint creates its database on the first request. Register, check your inbox for the code, and start your first timer.

## Keeping it safe

- Never upload `bin/`, `config/` or `var/` into the public folder.
- Check that `https://your-domain/config/local.php` doesn't show your settings. It should return a "not found" or a redirect.
- Back up `var/data/app.sqlite`. It's a single file, so a copy is a complete backup.

## Prefer not to host it?

That's fine too. The hosted version at [hourflint.com](/) is free and runs exactly the same open-source code.
