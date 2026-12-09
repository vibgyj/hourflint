---
title: You can now delete your Hourflint account, completely
description: New in Hourflint - delete your account and every time entry in it from Settings or the API. No soft delete, no hidden copy, and a public page that explains exactly what goes.
date: 2026-12-09
tags: updates, privacy
---

Your time tracking data is a fairly detailed record of your working life: what you worked on, for whom, and when. You should be able to take it out, and you should be able to get rid of it.

Until now Hourflint couldn't do the second part. If you wanted to leave, the best you could do was delete your entries one by one and stop signing in. Your account itself stayed. That's fixed: you can now permanently delete your account, and everything in it, in a few seconds.

## Delete from Settings

Open **Settings** and scroll to the bottom. The new **Delete account** section lists exactly what will be removed. Type `DELETE` in the box and press **Delete my account**.

Typing the word is deliberate. A single button is too easy to hit by accident, and this one can't be undone. After that you're signed out, this device forgets your login, and you land on a page confirming the account is gone. We also send one last email to your address, so you have a record that it happened.

## What actually gets deleted

Everything. That means:

- your profile: name, email address, timezone and theme
- every category, task and time entry
- your preferences, such as the auto-stop limit and history range
- every API token and "remember me" sign-in, so apps, scripts and AI assistants connected to your account stop working straight away
- any sign-in codes still waiting in your inbox

There's no soft delete. Many services "delete" an account by hiding it and keeping the data in case you come back. Hourflint removes the rows from the database. If you register again later with the same email, you start with a new, empty account.

If you want a copy of your data first, download it before you delete. The [JSON API](https://github.com/vibgyj/hourflint#json-api) returns all your entries from `GET /api/v1/entries`.

## Delete from the API

Developers can delete an account with one call:

```
curl -X DELETE https://hourflint.com/api/v1/me \
  -H "Authorization: Bearer $TOKEN"
```

It answers `204 No Content`. After that, every token for the account is rejected. If your network blocks `DELETE` requests, send a `POST` with the header `X-HTTP-Method-Override: DELETE` instead. Apps built on Hourflint can use this to offer account deletion in their own settings, which app stores require.

## If you can't sign in

Hourflint has no passwords. You sign in with a code sent to your email, so if you can still read that inbox, you can sign in and delete your account yourself.

If you've lost access to that email address, write to us. The full details are on the public [Delete your account](/delete-account) page, which also explains what happens to server logs. It is linked in the footer of hourflint.com, so you can find it without signing in.

## Self-hosting?

Account deletion is in the open-source code too. Pull the latest version from [GitHub](https://github.com/vibgyj/hourflint). There's no database migration to run. To show your own contact address on the delete-account page, set `APP_CONTACT_EMAIL`, or add `contact_email` under `app` in `config/local.php`.

Questions or ideas? [Open an issue](https://github.com/vibgyj/hourflint/issues).
