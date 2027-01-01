# Hourflint

Deployment-ready vanilla PHP 8.2 + SQLite time tracker with passwordless OTP auth.

> Formerly **Sprintask**. Existing deployments keep working: the legacy `SPRINTASK_ROOT` environment variable is still read as a fallback for `HOURFLINT_ROOT`. Session cookies were renamed, so signed-in users are logged out once after upgrading.

## Stack
- PHP 8.2+ (no framework, no Composer dependencies)
- SQLite (PDO)
- Minimal vanilla JS + custom CSS
- Docker (local) + cPanel-ready layout

## Directory layout
- `public/` → **only** web root (set as document root)
- `config/` → app config
- `database/` → schema
- `src/` → services + routing
- `templates/` → server-rendered views
- `content/blog/` → blog posts (Markdown with front matter)
- `var/data/app.sqlite` → private DB file (outside public)
- `var/log/mail.log` → private dev mail log (outside public)

## Deployment modes
- **Root-domain / dedicated-domain mode (existing default):** set web docroot to `public/`.
- **Split cPanel subdirectory mode (new):** keep private app outside `public_html`, expose only front-controller/assets under a URL subdirectory (for example `/hourflint/`).

### How app-root resolution works
- `public/index.php` resolves application root in this order:
  1. `HOURFLINT_ROOT` from real server environment (`getenv` / server env)
  2. fallback: parent directory of the public folder (`dirname(__DIR__)` behavior)
- It then requires `<app-root>/src/bootstrap.php`.
- If bootstrap is missing, it returns HTTP 500 with a safe misconfiguration message.
- No host-specific absolute path is committed in repository code.

### How mount/base-path resolution works
- Routing and URL generation derive base path from runtime script location (for example `/hourflint/index.php` => `/hourflint`, `/index.php` => root).
- `APP_BASE_URL` path component is optional and acts as explicit override.
- Redirects, links, form actions, and static asset URLs are generated with this base path so both `/` and `/hourflint/` deployments work.

## Features
- Passwordless register/login with 6-digit OTP
  - hashed OTP, single-use, 10-minute expiry
  - resend cooldown, max attempts, email/IP request throttles
  - prior active challenge replaced on resend
  - optional demo account (`security.demo_login` in `config/local.php`) that signs in with a fixed code and gets no email, for demos and app store reviews; rate limits and the attempt limit still apply
- Category/task CRUD scoped to authenticated user
- Timer start/stop + manual entry add/edit/delete
- One active timer per user via SQLite partial unique index
- Transactional timer and destructive delete operations
- Composite ownership FKs with cascades
- Week/month reports with timezone-aware clipping in PHP
  - Monday-start weeks
  - period clipping for overlaps and running timer
- Theme: system default + persisted light/dark override
- JSON API (`/api/v1`) with bearer tokens, manageable under Settings → API tokens
- MCP server (`/mcp`) so AI assistants like Claude and Cursor can start/stop timers and read reports
- Public landing page and Markdown blog with RSS, sitemap, llms.txt and SEO metadata
- CSRF protection + strict session settings + session regeneration on login
- Private admin pages (`/admin`) with usage totals, anonymous visit counts and a list of users
- Optional news by email, opt-in only, with unsubscribe links and a subscriber export
- Account deletion from Settings → Delete account or `DELETE /api/v1/me`, with a public how-to page at `/delete-account`

## Public site and blog
- Signed-out visitors to `/` see a landing page (`templates/site/`, `public/assets/site.css`, `site.js`) with an animated demo. Signed-in users go straight to the dashboard.
- `/blog` lists posts from `content/blog/*.md`. `/blog/<slug>` shows one post. `/blog/feed.xml` is the RSS feed, and `/sitemap.xml` and `/robots.txt` are generated.
- `/llms.txt` and `/llms-full.txt` ([llmstxt.org](https://llmstxt.org)) give AI assistants a Markdown summary of the site; the full version adds the FAQ and every post. The FAQ text lives in `src/Site/SiteContent.php` and also feeds the home page and its FAQPage JSON-LD.
- `robots.txt` names the main AI crawlers (GPTBot, ClaudeBot, PerplexityBot, Google-Extended and others) and gives them the same rules as other crawlers. Remove one from the list in `Application::routeSite()` to opt it out.
- Pages include canonical URLs, Open Graph tags and JSON-LD. App pages (sign-in, dashboard, settings) are `noindex`.
- Set `app.base_url` to the full public URL in production, so canonical links, the feed and the sitemap use the right host.
- On a private instance, set `'site' => ['enabled' => false]` in `config/local.php` to skip the landing page and blog.

### Writing a post
Create `content/blog/YYYY-MM-DD-your-slug.md`:

```markdown
---
title: How to track time
description: One or two sentences for search results and link previews.
date: 2026-11-29
tags: time tracking, tips
---

Your post in Markdown: headings, lists, links, **bold**, `code`, fenced code blocks, quotes and images.
```

Optional front-matter fields: `updated`, `author`, `slug`, and `draft: true`. Posts dated in the future stay hidden until that day (UTC). Raw HTML in posts is escaped. On cPanel, upload the file to the private app's `content/blog/`.

## Admin page and visit counts
`/admin` shows totals across all accounts: users, active users, signups, hours tracked and visits.

**See all users** on that page opens a popup that lists the accounts (loaded only then, from `/admin/users`): name, email, date joined, the last day they tracked time and their total hours. Nothing here shows what anyone tracked: no categories, tasks or entries. Only accounts marked **Yes** under News agreed to get news by email (see [News by email](#news-by-email)).

### Give yourself admin access
There is no separate admin account or password. An ordinary account becomes an admin when its email is listed in the server's config. By default nobody is.

1. Register on your instance as usual, if you haven't yet.
2. List the email you sign in with:
   - **cPanel or plain PHP:** in `config/local.php` (copy `config/local.php.example` if you don't have one), inside the returned array:

     ```php
     'admin' => ['emails' => ['you@your-domain.com']],
     ```

   - **Docker:** in `.env`, then run `docker compose up -d` again. Separate several addresses with commas:

     ```
     ADMIN_EMAILS=you@your-domain.com
     ```

3. Reload the app while signed in. An **Admin** link appears in the menu.

To remove an admin, take the email off the list. If you use both places, `config/local.php` wins: its list replaces `ADMIN_EMAILS`. Signed-in users who aren't listed get a 404 at `/admin`; if you see one, check that the email matches the one under Settings → Delete account.

### Visit counts
Visits are signed-out views of the public pages (home, blog, sign-in, sign-up, delete-account), kept in `visit_stats` as daily totals per page, device type, platform, browser and country:
- No IP address or user agent is stored, and no extra cookie is set. Nothing is sent to another service. Known bots are skipped.
- A visit is counted at most once a day per browser session. Visitors who block cookies count again on each page.
- The country comes from Cloudflare's `CF-IPCountry` header, or from Apache's GeoIP/MaxMind module (`GEOIP_COUNTRY_CODE`, `MM_COUNTRY_CODE`). Without one of these it is `Unknown`.
- Turn counting off with `'stats' => ['visits' => false]`.

## News by email
Off by default. When turned on, sign-up and Settings show an unticked box asking people if they want news by email:

```php
'news' => [
    'enabled' => true,
    'label' => 'Email me about new apps and features.',
    'sender' => 'Your name or company',
],
```

Set `app.contact_email` too: it's shown next to the box. Set `app.base_url` so that unsubscribe links use the right address.

- **Nobody is subscribed until they tick the box**, including accounts from before you turned it on. Those accounts are asked once, with a small prompt on the dashboard, and can change their answer in Settings.
- `news_subscriptions` records when and where each person agreed, and the wording they saw.
- **Hourflint doesn't send the news.** An admin downloads the subscribers as a CSV from **Admin → See all users** (`/admin/news.csv`) and sends with a mail tool. Download a fresh copy before each mailing, so people who have unsubscribed are left out.
- **Unsubscribe links:** the CSV has a personal `unsubscribe_url` for each person. Put it in every email. It opens a page with one button and needs no sign-in. It goes on working if you turn the box off later.
- Many mail apps can show their own unsubscribe button. To support it, send the same URL in these headers: `List-Unsubscribe: <unsubscribe_url>` and `List-Unsubscribe-Post: List-Unsubscribe=One-Click`.

Laws on marketing email differ by country, and many also require your postal address in each email. Check the rules that apply to you.

## JSON API
A stateless JSON API lives at `/api/v1`. Requests and responses are JSON. Times in responses are UTC ISO 8601 (`2026-11-29T14:05:00Z`). Times in requests can be ISO 8601 with an offset (`Z` or `-05:00`) or Unix seconds.

Errors look like `{"error": {"code": "invalid", "message": "..."}}`. The status codes are 400 (bad JSON), 401 (`unauthenticated`/`invalid_code`), 404, 405, 409 (`conflict`, for example a duplicate name), 422 (`invalid`), 429 (`rate_limited`) and 500.

### Authentication
Send `Authorization: Bearer <token>` on every call except the auth endpoints. There are two ways to get a token:
- **Settings → API tokens** in the web app (handy for scripts).
- **Email code**, the same passwordless flow as the web app:

```bash
curl -X POST https://your-host/api/v1/auth/request-code \
  -H "Content-Type: application/json" \
  -d '{"email": "you@example.com", "purpose": "login"}'
# -> 202 {"status": "sent"}   (same answer whether or not the account exists)

curl -X POST https://your-host/api/v1/auth/verify-code \
  -H "Content-Type: application/json" \
  -d '{"email": "you@example.com", "purpose": "login", "code": "123456", "device_name": "My laptop"}'
# -> 201 {"token": "hf_...", "token_type": "Bearer", "user": {...}}
```

Use `"purpose": "register"` plus `"name"` to create an account. Tokens don't expire. They're revoked by `POST /api/v1/auth/logout`, from Settings, or by signing in with "log out of other devices". Only a hash of each token is stored.

### Endpoints
| Method | Path | Notes |
| --- | --- | --- |
| GET | `/api/v1` | Name and version (no auth) |
| POST | `/auth/request-code` | `{email, purpose: login\|register, name?}` |
| POST | `/auth/verify-code` | `{email, purpose, code, name?, device_name?}` → token |
| POST | `/auth/logout` | Revokes the token used for the call |
| GET | `/tokens` | The user's tokens (signed-in devices): `{tokens: [{id, name, prefix, created_at, last_used_at, current}]}`, newest first. `prefix` is the token's first characters (`hf_` + 6), as shown in Settings; `current` is the token making the call. Full token values are never returned |
| DELETE | `/tokens/{id}` | Revokes one of the user's tokens → `204` (`404` for an unknown id or another user's token). Revoking the current token works like `/auth/logout`. Needs a bearer token |
| GET, PATCH, DELETE | `/me` | `{user, preferences}`. PATCH `{name?, timezone?, theme?, history_range?, auto_stop_minutes?}` (`history_range` is `24h\|7d\|30d`; `auto_stop_minutes` is 0 for off, up to 1440). DELETE permanently deletes the account and all its data → `204`; every token stops working |
| GET, POST | `/categories` | GET `?sort=name\|recent` (recent: most recently used first). POST `{name}` |
| GET, PATCH, DELETE | `/categories/{id}` | PATCH `{name}`. DELETE fails (422) while it has time entries |
| GET, POST | `/tasks` | GET `?category_id=&sort=name\|recent`. POST `{category_id, name}` or `{category_name, name}` (find-or-create) |
| GET, PATCH, DELETE | `/tasks/{id}` | PATCH `{name}`. DELETE fails (422) while it has time entries |
| GET | `/timer` | `{running, entry, server_time}` |
| POST | `/timer/start` | `{task_id}` or `{category_name, task_name}`, optional `started_at`. Switches if another task is running |
| POST | `/timer/stop` | Optional `ended_at`. Returns the stopped entry |
| GET, POST | `/entries` | GET `?from=&to=&task_id=&limit=` (newest first, limit up to 1000, default 100). POST `{task_id, started_at, ended_at}` |
| GET, PATCH, DELETE | `/entries/{id}` | PATCH any of `{task_id, started_at, ended_at}` |
| GET | `/reports` | `?range=24h\|7d\|30d&aggregate=24h\|7d\|30d&start=YYYY-MM-DDTHH:MM&category_id=&task_id=` (start is in the user's timezone; `start_defaulted` in the response says whether the default start was used) |
| GET | `/history` | `?range=24h\|7d\|30d` (default: the saved `history_range`). Rolling window ending now, as on the dashboard: category → task → completed entries, each with `duration_seconds` and `seconds_in_range`. The running timer is left out; get it from `/timer` |
| GET | `/activity` | `?period=last&category_id=&task_id=`. Tracked seconds per day in the user's timezone, for an activity map. `period` is `last` (the last 12 months, the default) or one of the previous four calendar years, such as `2025`; the response lists them in `periods`. Each day has a `level` from 0 to 4, relative to a busy day in the same data |

Paths in the table are relative to `/api/v1`. `started_at`/`ended_at` on the timer let a client that was offline record when something really happened. They can't be in the future, and must be after the running timer started; for a start, a running timer already past its auto-stop limit is stopped at the limit instead of blocking it. Auto-stop is judged at the time sent, so a stop or switch that arrives late still counts, unless another request has already auto-stopped the timer.

**From the web app's own pages:** scripts on a signed-in page can call the API with the browser's sign-in cookies instead of a token (same origin only, no CORS). Calls other than `GET` must send the page's CSRF token, from `<meta name="csrf-token">`, as an `X-CSRF-Token` header, or they get `403 csrf_failed`. A bearer token, when sent, always takes precedence. With a browser session, `POST /auth/logout` is a `400` (sign out with the web app's `/logout`) and `DELETE /me` is a `403` (delete the account from Settings). `GET /tokens` works (no token is `current`), but `DELETE /tokens/{id}` is a `403` (revoke tokens from Settings).

If a proxy blocks `PATCH`/`DELETE`, send `POST` with `X-HTTP-Method-Override: PATCH` (or `DELETE`, which also covers `DELETE /me`). On cPanel/FastCGI hosts, `public/.htaccess` forwards the `Authorization` header to PHP.

```bash
TOKEN=hf_...
curl -X POST https://your-host/api/v1/timer/start -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" -d '{"category_name": "Client work", "task_name": "Landing page"}'
curl -X POST https://your-host/api/v1/timer/stop -H "Authorization: Bearer $TOKEN"
curl "https://your-host/api/v1/reports?range=7d&aggregate=24h" -H "Authorization: Bearer $TOKEN"
```

## MCP server (AI assistants)
Hourflint has a built-in [Model Context Protocol](https://modelcontextprotocol.io) server at `/mcp`, so AI assistants such as Claude and Cursor can track time for you ("start a timer for the landing page", "how much did I spend on client work this week?").

- **Transport:** Streamable HTTP, stateless. Each `POST /mcp` carries one JSON-RPC 2.0 message (or a batch) and gets a JSON response. There are no sessions or server-sent streams.
- **Auth:** the same bearer token as the JSON API (Settings → API tokens). OAuth isn't supported yet, so use clients that let you set a header.
- **Tools:**
  - `get_profile`, `get_timer`
  - `start_timer`, `stop_timer`
  - `list_categories`, `list_tasks`, `create_task`
  - `list_entries`, `add_entry`, `edit_entry`, `delete_entry`
  - `get_report`

  Each tool calls the JSON API internally, so validation and behaviour are identical. Task names are matched case-insensitively or created, as in the web app.

Claude Code:

```bash
claude mcp add --transport http hourflint https://your-host/mcp --header "Authorization: Bearer hf_..."
```

Cursor (`~/.cursor/mcp.json`) and other clients that accept a URL and headers:

```json
{
  "mcpServers": {
    "hourflint": {
      "url": "https://your-host/mcp",
      "headers": { "Authorization": "Bearer hf_..." }
    }
  }
}
```

Clients that only run local (stdio) servers can bridge to it with [`mcp-remote`](https://www.npmjs.com/package/mcp-remote): `npx mcp-remote https://your-host/mcp --header "Authorization: Bearer hf_..."`.

## Local setup (Docker)
1. Copy `.env.example` to `.env` and adjust values.
2. Run:
   - `docker compose up --build`
3. Open `http://localhost:8080`

> Note: this app is vanilla PHP and does **not** parse `.env` itself. Docker exports variables from `.env`; plain cPanel upload of a `.env` file alone does nothing.

Persistence:
- `compose.yaml` bind-mounts `./var/data` and `./var/log`

## Local setup (without Docker)
1. Ensure PHP 8.2+ with `pdo_sqlite` enabled.
2. Create writable directories:
   - `var/data`
   - `var/log`
3. Run migration:
   - `php bin/migrate.php`
4. Serve `public/` as docroot.

If using PHP built-in server for quick local checks:
- `APP_ENV=development php -S 127.0.0.1:8080 -t public`
- Do **not** pass `public/index.php` as a router script: it would route every request, including `/assets/*.css` and `.js`, through the app, which redirects them and leaves pages unstyled. Without a router, the built-in server serves existing files directly and falls back to `public/index.php` for app routes.
- `APP_ENV=development` makes OTP codes go to `var/log/mail.log` instead of `mail()`.

## Mail behavior
- Production: native PHP `mail()` via host local MTA (cPanel typical setup)
  - Every send attempt is recorded (without the OTP code) in `var/log/mail-send.log`.
  - `mail()` returning true only means the local MTA accepted the message. Later rejections by the recipient's provider show up in cPanel → Email → Track Delivery, not in the app.
  - If `mail.from_address` is empty, invalid or a placeholder domain (`example.com/.org/.net`), OTP requests fail immediately with a "not set up" message and an `error_log` entry. Set a real address on your own domain in `config/local.php`.
- Development/local OTP emails (including one-time codes) are written to `var/log/mail.log`

Inspect/follow OTP mail log:
- Host: `tail -n 20 var/log/mail.log` (inspect), `tail -f var/log/mail.log` (follow)
- Docker (`app` service): `docker compose exec app sh -lc 'tail -n 20 /var/www/html/var/log/mail.log'` (inspect), `docker compose exec app sh -lc 'tail -f /var/www/html/var/log/mail.log'` (follow)

Sender values come from environment/private config:
- `MAIL_FROM_ADDRESS`
- `MAIL_FROM_NAME`

## cPanel split deployment (served at `https://example.com/hourflint/`)

Target layout:
- Private app root: `/home/cpanel-user/private-app`
- Public URL directory: `/home/cpanel-user/public_html/example-site/hourflint`

### 1) Place private application files outside web root
Copy these into `/home/cpanel-user/private-app`:
- `bin/`
- `config/`
- `database/`
- `content/`
- `src/`
- `templates/`
- `var/`

### 2) Place only public files in URL directory
Copy these into `/home/cpanel-user/public_html/example-site/hourflint`:
- `index.php`
- `.htaccess`
- `bootstrap_resolver.php`
- `assets/`

Never copy these private directories under the public URL directory: `bin/`, `config/`, `content/`, `database/`, `src/`, `templates/`, `var/`.

### 3) Configure `HOURFLINT_ROOT` in real server environment
Set to:
- `/home/cpanel-user/private-app`

Recommended options depend on host:
- cPanel/host UI env-variable support (preferred)
- Apache include/vhost-level env config (host-managed)
- optional `.htaccess SetEnv` only if host allows it

`SetEnv` is host-dependent because `.htaccess` directives are ignored when Apache `AllowOverride None` is in effect.

### 4) Configure app URL + private overrides
Create `/home/cpanel-user/private-app/config/local.php` (not committed), for example:

```php
<?php

return [
    'app' => [
        'base_url' => 'https://example.com/hourflint/',
    ],
    // Accounts that can open /admin:
    // 'admin' => ['emails' => ['you@example.com']],
    // Optional host-specific overrides:
    // 'mail' => [...],
    // 'db' => ['path' => '/home/cpanel-user/private-app/var/data/app.sqlite'],
];
```

### 5) Permissions
Ensure PHP user can write:
- `/home/cpanel-user/private-app/var/data`
- `/home/cpanel-user/private-app/var/log`

### 6) Initialize schema (no Terminal/SSH)
- For this current app, a normal browser request is enough: `src/bootstrap.php` runs `Database::migrate()` during app bootstrap.
- The current `database/schema.sql` is repeat-safe for startup because it uses `CREATE TABLE IF NOT EXISTS` and `CREATE INDEX IF NOT EXISTS`.
- After upload + permissions, open the app once in the browser to initialize/update the SQLite schema.

If your host provides shell access, CLI migration is still available from private root:
- `php bin/migrate.php`

⚠️ This browser-startup behavior is specific to the current schema/bootstrap design. Future non-idempotent schema changes (for example `ALTER`/data backfills) still need an explicit migration path.

⚠️ Never publish `bin/migrate.php` on the web (even temporarily). It is a CLI-oriented script with no web auth guard.

### 7) Verify HTTP behavior
Expected success:
- `https://example.com/hourflint/`
- `https://example.com/hourflint/reports`

Expected non-exposure (not downloadable source/data):
- `https://example.com/hourflint/config/local.php`
- `https://example.com/hourflint/database/schema.sql`
- `https://example.com/hourflint/var/data/app.sqlite`

These should return 403/404 (or your host's equivalent deny response), never file contents.

## Future dedicated-domain deployment
When moving to a dedicated domain/subdomain that can point directly at `public/`:
- Set document root to `<repo-or-app-root>/public`
- Unset `HOURFLINT_ROOT` (or leave empty)
- Set `APP_BASE_URL`/`app.base_url` path to `/` (for example `https://app.example.com/`)
- Keep private directories outside `public/` as before

## Security notes
- CSRF token required for all POST actions
- Session strict mode + HttpOnly + SameSite=Lax cookies
- Session ID regeneration on successful auth
- Mail headers sanitized to prevent header injection via newlines
- Split deployment keeps non-public files outside the web root boundary
- `.htaccess` behavior is host-dependent (`AllowOverride`); test it explicitly

## Tests
Run dependency-free tests:

```bash
php tests/run.php
```

Coverage includes:
- OTP lifecycle + dev mail logging
- ownership enforcement and cascades
- one-active-timer invariant
- report aggregation/clipping across DST boundary
- base-path-aware routing/link generation for `/` and `/hourflint`
- app-root resolution default/override behavior for public entrypoint
- admin totals, visit counting and admin access
- news by email: opt-in at sign-up and in Settings, unsubscribe links, subscriber export
- JSON API: bearer tokens, auth by email code, CRUD, timer switching with client timestamps, reports, cross-user isolation
- JSON API from a browser session: token precedence, rolling history with clipping, preferences validation
- account deletion: nothing of the user left in any table, other users untouched, tokens and remember-me cookies rejected
- Markdown rendering (escaping, safe links) and blog front-matter parsing
