// Shared helpers for pages that talk to /api/v1 (dashboard.js, reports.js):
// an API client, formatting in the user's timezone, and a category > task
// (> entry) tree renderer that produces the same markup as
// templates/partials/time_tree.php. Keep the two renderers in step.
window.Hourflint = (() => {
  'use strict';

  // ---------------------------------------------------------------------
  // API (same-origin, signed-in session; writes carry the page's CSRF token)
  // ---------------------------------------------------------------------

  class ApiError extends Error {
    constructor(status, code, message) {
      super(message);
      this.status = status;
      this.code = code;
    }
  }

  function createApi(apiBase) {
    const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
    return async function api(method, path, body) {
      const headers = { Accept: 'application/json' };
      if (method !== 'GET') headers['X-CSRF-Token'] = csrf;
      if (body !== undefined) headers['Content-Type'] = 'application/json';
      let response;
      try {
        response = await fetch(apiBase + path, {
          method,
          headers,
          credentials: 'same-origin',
          body: body === undefined ? undefined : JSON.stringify(body),
        });
      } catch (_error) {
        throw new ApiError(0, 'network', 'Could not reach the server. Check your connection and try again.');
      }
      if (response.status === 204) return null;
      let data = null;
      try {
        data = await response.json();
      } catch (_error) {
        data = null;
      }
      if (!response.ok) {
        throw new ApiError(
          response.status,
          data?.error?.code || 'error',
          data?.error?.message || 'Something went wrong. Please try again.'
        );
      }
      return data;
    };
  }

  // Signed out, or the page's CSRF token went stale: a reload gets a fresh
  // page (or the sign-in page).
  const needsReload = (error) => error instanceof ApiError && (error.status === 401 || error.code === 'csrf_failed');

  const csrfToken = () => document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

  // ---------------------------------------------------------------------
  // Formatting (mirrors App\Util and the PHP date formats used in templates)
  // ---------------------------------------------------------------------

  const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  const pad = (n) => String(n).padStart(2, '0');
  const esc = (value) => String(value).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' }[c]));
  const formatHours = (sec) => { const s = Math.max(0, sec); return `${Math.floor(s / 3600)}h ${pad(Math.floor((s % 3600) / 60))}m`; };
  const formatDuration = (sec) => `${pad(Math.floor(sec / 3600))}h ${pad(Math.floor((sec % 3600) / 60))}m ${pad(sec % 60)}s`;
  // PHP's round($x, 1) as echoed by the templates.
  const percent = (part, total) => Math.round((part / total) * 1000) / 10;

  // Times in the user's timezone, which may differ from the browser's.
  function timeFormatter(timezone) {
    const parts = new Intl.DateTimeFormat('en-US', {
      timeZone: timezone,
      weekday: 'short',
      year: 'numeric',
      month: '2-digit',
      day: '2-digit',
      hour: '2-digit',
      minute: '2-digit',
      second: '2-digit',
      hourCycle: 'h23',
    });
    const zoned = (ms) => {
      const p = {};
      for (const part of parts.formatToParts(new Date(ms))) p[part.type] = part.value;
      return { y: +p.year, mo: +p.month, d: +p.day, h: +p.hour % 24, mi: +p.minute, s: +p.second, wd: p.weekday };
    };
    const clock12 = (z) => `${pad(z.h % 12 || 12)}:${pad(z.mi)} ${z.h < 12 ? 'AM' : 'PM'}`;
    const day = (z) => `${z.wd} ${pad(z.d)} ${MONTHS[z.mo - 1]}`;
    const fmt = {
      date: (ms) => { const z = zoned(ms); return `${z.y}-${pad(z.mo)}-${pad(z.d)}`; },     // Y-m-d
      time: (ms) => clock12(zoned(ms)),                                                      // h:i A
      dateTime: (ms) => `${fmt.date(ms)} ${fmt.time(ms)}`,                                   // Y-m-d h:i A
      day: (ms) => day(zoned(ms)),                                                           // D d M
      short: (ms) => { const z = zoned(ms); return `${day(z)}, ${clock12(z)}`; },            // D d M, h:i A
      long: (ms) => { const z = zoned(ms); return `${day(z)} ${z.y}, ${clock12(z)}`; },      // D d M Y, h:i A
      input: (ms) => { const z = zoned(ms); return `${z.y}-${pad(z.mo)}-${pad(z.d)}T${pad(z.h)}:${pad(z.mi)}`; }, // Y-m-d\TH:i
      // A datetime-local value in this timezone to an ISO UTC string, or null.
      inputToIso: (value) => {
        const m = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})$/.exec(value || '');
        if (!m) return null;
        const wall = Date.UTC(+m[1], +m[2] - 1, +m[3], +m[4], +m[5]);
        const offsetAt = (ms) => { const z = zoned(ms); return Date.UTC(z.y, z.mo - 1, z.d, z.h, z.mi, z.s) - ms; };
        // Second pass settles times near a DST change.
        const utc = wall - offsetAt(wall - offsetAt(wall));
        return new Date(utc).toISOString().replace(/\.\d{3}Z$/, 'Z');
      },
    };
    return fmt;
  }

  // ---------------------------------------------------------------------
  // Tree (same markup as templates/partials/time_tree.php)
  // ---------------------------------------------------------------------

  /**
   * Renders an API tree ({total_seconds, categories: [{tasks: [{entries?}]}]})
   * into container, keeping which categories/tasks the user had toggled.
   *
   * opts: fmt (from timeFormatter), withItems, editable, resume,
   * runningTaskId, emptyText, appBase and range (for the form fallbacks).
   */
  function renderTree(container, tree, opts) {
    const closedCategories = new Set(Array.from(container.querySelectorAll('details.tree-category:not([open])'), (n) => n.dataset.categoryId));
    const openTasks = new Set(Array.from(container.querySelectorAll('details.tree-task[open]'), (n) => n.dataset.taskId));
    container.innerHTML = treeHtml(tree, opts, closedCategories, openTasks);
  }

  function treeHtml(tree, opts, closedCategories = new Set(), openTasks = new Set()) {
    if (!tree.categories.length) {
      return `<p class="muted tree-empty">${esc(opts.emptyText || 'No tracked time in this range.')}</p>`;
    }
    const total = Math.max(1, tree.total_seconds);
    const bar = (seconds) => {
      const pct = percent(seconds, total);
      return `<span class="tree-bar" aria-hidden="true"><span style="width:${pct}%"></span></span><span class="tree-pct">${pct}%</span>`;
    };
    const resumeForms = new Set();
    const resumeCell = (task) => {
      if (!opts.resume) return '';
      if (task.id === opts.runningTaskId) {
        return '<span class="tree-action"><span class="badge-running">Running</span></span>';
      }
      resumeForms.add(task.id);
      return `<span class="tree-action"><button type="submit" form="resume-task-${task.id}" class="btn-resume" title="Start a new timer for ${esc(task.name)}">`
        + '<svg viewBox="0 0 16 16" aria-hidden="true"><path d="M5 3.5v9l7-4.5z" fill="currentColor"/></svg>Resume</button></span>';
    };
    const spacer = opts.resume ? '<span class="tree-action" aria-hidden="true"></span>' : '';

    let html = `<div class="time-tree${opts.resume ? ' has-actions' : ''}">`;
    for (const category of tree.categories) {
      html += `<details class="tree-node tree-category" data-category-id="${category.id}"${closedCategories.has(String(category.id)) ? '' : ' open'}>`
        + `<summary><span class="tree-label">${esc(category.name)}</span>${bar(category.seconds)}`
        + `<span class="tree-dur">${esc(formatHours(category.seconds))}</span>${spacer}</summary>`
        + '<div class="tree-children">';
      for (const task of category.tasks) {
        const summary = `${bar(task.seconds)}<span class="tree-dur">${esc(formatHours(task.seconds))}</span>`;
        if (!opts.withItems) {
          html += `<div class="tree-node tree-task tree-leaf"><div class="tree-row"><span class="tree-label">${esc(task.name)}</span>${summary}${resumeCell(task)}</div></div>`;
          continue;
        }
        const count = task.entries.length;
        html += `<details class="tree-node tree-task" data-task-id="${task.id}"${openTasks.has(String(task.id)) ? ' open' : ''}>`
          + `<summary><span class="tree-label">${esc(task.name)} <small class="tree-count">${count} ${count === 1 ? 'entry' : 'entries'}</small></span>`
          + `${summary}${resumeCell(task)}</summary>`
          + `<ul class="tree-items">${task.entries.map((entry) => entryHtml(entry, opts)).join('')}</ul></details>`;
      }
      html += '</div></details>';
    }
    for (const taskId of resumeForms) {
      html += `<form id="resume-task-${taskId}" method="post" action="${esc(opts.appBase)}/timer/resume" hidden>${hiddenInputs({ task_id: taskId, range: opts.range })}</form>`;
    }
    return `${html}</div>`;
  }

  const hiddenInputs = (fields) => Object.entries({ _csrf: csrfToken(), ...fields })
    .map(([name, value]) => `<input type="hidden" name="${esc(name)}" value="${esc(value)}">`).join('');

  function entryHtml(entry, opts) {
    const { fmt } = opts;
    const id = entry.id;
    const start = Date.parse(entry.started_at);
    const end = entry.ended_at === null ? null : Date.parse(entry.ended_at);
    let endText = 'running';
    if (end !== null) endText = fmt.date(start) === fmt.date(end) ? fmt.time(end) : fmt.short(end);
    const fullRange = `${fmt.dateTime(start)} → ${end === null ? 'running' : fmt.dateTime(end)}`;
    const clipped = entry.seconds_in_range;
    const full = entry.duration_seconds;
    const editable = opts.editable && end !== null;
    const formFields = { entry_id: id, range: opts.range };

    let html = `<li class="tree-item" id="entry-${id}"${end === null ? '' : ` data-ended-at="${end / 1000}"`}><div class="tree-row">`
      + `<span class="tree-label" title="${esc(fullRange)}">${esc(fmt.short(start))} → ${esc(endText)}</span>`
      + `<span class="tree-dur">${esc(formatDuration(clipped))}`
      + (clipped < full ? ` <small class="tree-partial" title="Only the part inside this range is counted">of ${esc(formatHours(full))}</small>` : '')
      + '</span>';
    if (editable) {
      html += `<form method="post" action="${esc(opts.appBase)}/entries/trim" class="entry-trim-form">${hiddenInputs(formFields)}`;
      for (const [minutes, label] of [[1, '1m'], [10, '10m'], [60, '1h']]) {
        const fits = full > minutes * 60;
        const what = minutes === 60 ? '1 hour' : `${minutes} minute${minutes === 1 ? '' : 's'}`;
        html += `<button type="submit" name="minutes" value="${minutes}" class="btn-trim"`
          + ` title="${esc(fits ? `Subtract ${what} from the end` : `Entry is shorter than ${what}`)}"`
          + ` aria-label="Subtract ${what}"${fits ? '' : ' disabled'}>−${label}</button>`;
      }
      html += '</form>'
        + `<button type="button" class="entry-edit-toggle" data-entry-edit-toggle aria-expanded="false" aria-controls="entry-detail-${id}" data-entry-id="${id}">Edit</button>`;
    }
    html += '</div>';
    if (editable) {
      html += `<div id="entry-detail-${id}" class="entry-detail-wrap" hidden>`
        + `<form method="post" action="${esc(opts.appBase)}/entries/update" class="entry-detail-form">${hiddenInputs(formFields)}`
        + `<label class="sr-only" for="entry-start-${id}">Start date and time</label>`
        + `<input id="entry-start-${id}" type="datetime-local" name="started_at" value="${esc(fmt.input(start))}" required>`
        + `<label class="sr-only" for="entry-end-${id}">End date and time</label>`
        + `<input id="entry-end-${id}" type="datetime-local" name="ended_at" value="${esc(fmt.input(end))}" required>`
        + '<button type="submit">Save</button></form>'
        + `<form method="post" action="${esc(opts.appBase)}/entries/delete" class="entry-delete-form" data-confirm="Delete this time entry?">${hiddenInputs(formFields)}`
        + '<button class="danger" type="submit">Delete</button></form>'
        + '</div>';
    }
    return `${html}</li>`;
  }

  // ---------------------------------------------------------------------
  // Activity map (same markup as templates/partials/activity_map.php)
  // ---------------------------------------------------------------------

  /** activity: from GET /activity. periodUrl(period): link for a period. */
  function activityHtml(activity, periodUrl) {
    // Calendar dates, so format them in UTC whatever the browser's timezone.
    const utc = timeFormatter('UTC');
    const days = activity.days;
    const offset = new Date(days[0].date).getUTCDay();
    const weeks = Math.ceil((offset + days.length) / 7);
    const label = (period) => (period === 'last' ? 'last 12m' : period);
    const summary = `${formatHours(activity.total_seconds)} tracked on ${activity.active_days} ${activity.active_days === 1 ? 'day' : 'days'}`;

    let months = '';
    let cells = '';
    days.forEach((day, i) => {
      const cell = offset + i;
      const week = Math.floor(cell / 7) + 1;
      // Named where the month starts, unless the name would not fit.
      if (day.date.endsWith('-01') && week <= weeks - 2) {
        months += `<span class="activity-month" style="grid-column:${week} / span 3">${MONTHS[+day.date.slice(5, 7) - 1]}</span>`;
      }
      const text = `${utc.day(Date.parse(day.date))} ${day.date.slice(0, 4)}: ${day.seconds > 0 ? formatHours(day.seconds) : 'nothing tracked'}`;
      cells += `<i class="activity-day" data-level="${day.level}" style="grid-area:${(cell % 7) + 2} / ${week}" title="${esc(text)}"></i>`;
    });
    const links = activity.periods.map((period) => `<a href="${esc(periodUrl(period))}" data-activity-period="${esc(period)}"${period === activity.period ? ' aria-current="true"' : ''}>${esc(label(period))}</a>`);
    return `<div class="activity-grid" style="--weeks:${weeks}" role="img" aria-label="Activity by day, ${esc(label(activity.period))}: ${esc(summary)}">${months}${cells}</div>`
      + `<div class="activity-foot"><span>${esc(summary)}</span><nav class="activity-periods" aria-label="Activity period">${links.join(' ')}</nav></div>`;
  }

  /**
   * Loads the map's data. A page left open over New Year can ask for a year
   * that is no longer offered; that gets the last 12 months instead.
   */
  async function fetchActivity(api, period, taskId = '') {
    const get = (value) => api('GET', `/activity?${new URLSearchParams({ period: value, task_id: taskId })}`);
    try {
      return await get(period);
    } catch (error) {
      if (error.status !== 422 || period === 'last') throw error;
      return get('last');
    }
  }

  /** Redraws the map, keeping keyboard focus on the period links. */
  function renderActivity(container, activity, periodUrl) {
    const hadFocus = container.contains(document.activeElement);
    container.innerHTML = activityHtml(activity, periodUrl);
    makeGridNavigable(container);
    if (hadFocus) container.querySelector('[data-activity-period][aria-current]')?.focus();
  }

  // A day's text is its title until the page's own tooltip takes over.
  const dayText = (day) => day.title || day.dataset.tip;

  // With JavaScript the grid is one tab stop that arrow keys move through. A
  // slider is the role whose value (the day) screen readers announce as it moves.
  function makeGridNavigable(container) {
    const grid = container.querySelector('.activity-grid');
    const days = grid.querySelectorAll('.activity-day');
    grid.tabIndex = 0;
    grid.setAttribute('role', 'slider');
    grid.setAttribute('aria-valuemin', '1');
    grid.setAttribute('aria-valuemax', String(days.length));
    setGridDay(grid, days.length - 1);
  }

  function setGridDay(grid, index) {
    const day = grid.querySelectorAll('.activity-day')[index];
    grid.setAttribute('aria-valuenow', String(index + 1));
    grid.setAttribute('aria-valuetext', dayText(day));
    return day;
  }

  /**
   * Calls onPeriod(period) for plain clicks on the period links, and shows a
   * day's time on hover, tap, or with the arrow keys.
   */
  function initActivity(container, onPeriod) {
    makeGridNavigable(container);
    const tip = document.createElement('div');
    tip.className = 'activity-tip';
    tip.setAttribute('aria-hidden', 'true');
    tip.hidden = true;
    document.body.append(tip);
    const hide = () => {
      tip.hidden = true;
      container.querySelector('.activity-day.is-current')?.classList.remove('is-current');
    };
    const show = (day) => {
      hide();
      if (day.title) { // replaces the slow native tooltip
        day.dataset.tip = day.title;
        day.removeAttribute('title');
      }
      day.classList.add('is-current');
      tip.textContent = dayText(day);
      tip.hidden = false;
      const at = day.getBoundingClientRect();
      const left = at.left + at.width / 2 - tip.offsetWidth / 2;
      tip.style.left = `${Math.max(8, Math.min(left, document.documentElement.clientWidth - tip.offsetWidth - 8))}px`;
      const above = at.top - tip.offsetHeight - 6;
      tip.style.top = `${above >= 8 ? above : at.bottom + 6}px`;
    };

    container.addEventListener('pointerover', (event) => {
      const day = event.target instanceof Element ? event.target.closest('.activity-day') : null;
      if (day) show(day);
      else hide();
    });

    const isGrid = (node) => node instanceof Element && node.matches('.activity-grid');
    const currentIndex = (grid) => Number(grid.getAttribute('aria-valuenow')) - 1;
    container.addEventListener('focusin', (event) => {
      const grid = event.target;
      if (isGrid(grid) && grid.matches(':focus-visible')) show(setGridDay(grid, currentIndex(grid)));
    });
    container.addEventListener('focusout', hide);
    container.addEventListener('keydown', (event) => {
      const grid = event.target;
      if (!isGrid(grid) || event.metaKey || event.ctrlKey || event.altKey) return;
      if (event.key === 'Escape') { hide(); return; }
      const last = Number(grid.getAttribute('aria-valuemax')) - 1;
      const now = currentIndex(grid);
      // Up and down are days, left and right are weeks, as drawn.
      const next = {
        ArrowUp: now - 1, ArrowDown: now + 1, ArrowLeft: now - 7, ArrowRight: now + 7, Home: 0, End: last,
      }[event.key];
      if (next === undefined) return;
      event.preventDefault();
      show(setGridDay(grid, Math.max(0, Math.min(last, next))));
    });
    // A lifted finger also "leaves"; keep the tip up until the next tap or scroll.
    container.addEventListener('pointerleave', (event) => { if (event.pointerType === 'mouse') hide(); });
    document.addEventListener('pointerdown', (event) => { if (!container.contains(event.target)) hide(); });
    window.addEventListener('scroll', hide, { passive: true });

    container.addEventListener('click', (event) => {
      const link = event.target instanceof Element ? event.target.closest('[data-activity-period]') : null;
      if (!link || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
      event.preventDefault();
      onPeriod(link.dataset.activityPeriod);
    });
  }

  // ---------------------------------------------------------------------
  // Page messages
  // ---------------------------------------------------------------------

  function createFlash(region) {
    let timer = 0;
    return function flash(type, message) {
      // Messages from the last full page load no longer apply.
      document.querySelectorAll('main > .flash').forEach((node) => node.remove());
      clearTimeout(timer);
      region.replaceChildren();
      if (!message) return;
      const node = document.createElement('div');
      node.className = `flash ${type}`;
      node.textContent = message;
      region.append(node);
      if (type === 'success') timer = window.setTimeout(() => node.remove(), 4000);
    };
  }

  return {
    ApiError, createApi, needsReload, createFlash,
    timeFormatter, formatHours, formatDuration, percent, esc, pad,
    renderTree, treeHtml, fetchActivity, renderActivity, initActivity,
  };
})();
