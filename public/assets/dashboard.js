// Dashboard: sends timer and entry actions to /api/v1 and updates the page in
// place, instead of a form post and a full reload for every click.
//
// The server renders the page first (and it still works without JavaScript);
// this script takes over its forms. History is re-rendered from GET /history
// with the same markup as templates/partials/time_tree.php, so keep the two
// in step.
(() => {
  'use strict';

  const root = document.querySelector('[data-dashboard]');
  if (!root || !window.fetch || !window.Intl) return;

  const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
  const apiBase = root.dataset.api || '/api/v1';
  const appBase = apiBase.replace(/\/api\/v1$/, '');
  const timezone = root.dataset.timezone || 'UTC';
  const autoStopAfter = parseInt(root.dataset.autoStopAfter || '0', 10);
  let range = root.dataset.range || '24h';

  const els = {
    status: root.querySelector('[data-timer-status]'),
    flash: root.querySelector('[data-dashboard-flash]'),
    runningForm: root.querySelector('[data-timer-running]'),
    runningCategory: root.querySelector('[data-running-category]'),
    runningTask: root.querySelector('[data-running-task]'),
    elapsed: root.querySelector('[data-elapsed]'),
    composer: root.querySelector('[data-timer-composer]'),
    historyTotal: root.querySelector('[data-history-total]'),
    historyTree: root.querySelector('[data-history-tree]'),
    rangeLinks: Array.from(root.querySelectorAll('[data-history-range]')),
    manualTask: root.querySelector('[data-manual-task]'),
  };

  // ---------------------------------------------------------------------
  // API
  // ---------------------------------------------------------------------

  class ApiError extends Error {
    constructor(status, code, message) {
      super(message);
      this.status = status;
      this.code = code;
    }
  }

  async function api(method, path, body) {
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
  }

  // Signed out, or the page's CSRF token went stale: a reload gets a fresh
  // page (or the sign-in page).
  const needsReload = (error) => error instanceof ApiError && (error.status === 401 || error.code === 'csrf_failed');

  // ---------------------------------------------------------------------
  // Formatting in the user's timezone (mirrors App\Util)
  // ---------------------------------------------------------------------

  const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  const partsFormatter = new Intl.DateTimeFormat('en-US', {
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
  const pad = (n) => String(n).padStart(2, '0');

  function zoned(ms) {
    const p = {};
    for (const part of partsFormatter.formatToParts(new Date(ms))) p[part.type] = part.value;
    return { y: +p.year, mo: +p.month, d: +p.day, h: +p.hour % 24, mi: +p.minute, s: +p.second, wd: p.weekday };
  }
  const clock12 = (z) => `${pad(z.h % 12 || 12)}:${pad(z.mi)} ${z.h < 12 ? 'AM' : 'PM'}`;
  const fmtDate = (ms) => { const z = zoned(ms); return `${z.y}-${pad(z.mo)}-${pad(z.d)}`; };
  const fmtTime = (ms) => clock12(zoned(ms));
  const fmtDateTime = (ms) => `${fmtDate(ms)} ${fmtTime(ms)}`;
  const fmtShort = (ms) => { const z = zoned(ms); return `${z.wd} ${pad(z.d)} ${MONTHS[z.mo - 1]}, ${clock12(z)}`; };
  const fmtInput = (ms) => { const z = zoned(ms); return `${z.y}-${pad(z.mo)}-${pad(z.d)}T${pad(z.h)}:${pad(z.mi)}`; };
  const formatHours = (sec) => { const s = Math.max(0, sec); return `${Math.floor(s / 3600)}h ${pad(Math.floor((s % 3600) / 60))}m`; };
  const formatDuration = (sec) => `${pad(Math.floor(sec / 3600))}h ${pad(Math.floor((sec % 3600) / 60))}m ${pad(sec % 60)}s`;

  // "YYYY-MM-DDTHH:MM" (a datetime-local value, in the user's timezone, which
  // may differ from the browser's) to an ISO UTC string, or null.
  function localInputToIso(value) {
    const m = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})$/.exec(value || '');
    if (!m) return null;
    const wall = Date.UTC(+m[1], +m[2] - 1, +m[3], +m[4], +m[5]);
    const offsetAt = (ms) => { const z = zoned(ms); return Date.UTC(z.y, z.mo - 1, z.d, z.h, z.mi, z.s) - ms; };
    // Second pass settles times near a DST change.
    const utc = wall - offsetAt(wall - offsetAt(wall));
    return new Date(utc).toISOString().replace(/\.\d{3}Z$/, 'Z');
  }

  const esc = (value) => String(value).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' }[c]));

  // ---------------------------------------------------------------------
  // Messages
  // ---------------------------------------------------------------------

  let flashTimer = 0;
  function flash(type, message) {
    // Messages from the last full page load no longer apply.
    document.querySelectorAll('main > .flash').forEach((node) => node.remove());
    clearTimeout(flashTimer);
    els.flash.replaceChildren();
    if (!message) return;
    const node = document.createElement('div');
    node.className = `flash ${type}`;
    node.textContent = message;
    els.flash.append(node);
    if (type === 'success') {
      flashTimer = window.setTimeout(() => node.remove(), 4000);
    }
  }

  // ---------------------------------------------------------------------
  // Timer
  // ---------------------------------------------------------------------

  const initialSince = parseInt(els.runningForm?.dataset.runningSince || '0', 10);
  let running = initialSince > 0
    ? { taskId: parseInt(els.runningForm.dataset.runningTaskId || '0', 10), startedMs: initialSince * 1000 }
    : null;
  let clockSkewMs = parseInt(root.dataset.serverNow || '0', 10) * 1000 - Date.now();
  let autoStopCheckedFor = 0;

  function tick() {
    if (!running || !els.elapsed) return;
    const seconds = Math.max(0, Math.floor((Date.now() + clockSkewMs - running.startedMs) / 1000));
    // The server stops the timer at the auto-stop limit; ask it once per entry.
    if (autoStopAfter > 0 && seconds >= autoStopAfter + 2 && autoStopCheckedFor !== running.startedMs) {
      autoStopCheckedFor = running.startedMs;
      checkAutoStop();
    }
    els.elapsed.textContent = `${pad(Math.floor(seconds / 3600))}:${pad(Math.floor((seconds % 3600) / 60))}:${pad(seconds % 60)}`;
  }

  async function checkAutoStop() {
    try {
      const { timer } = await refresh({ timer: true, history: true });
      if (timer && !timer.running) {
        flash('error', `Your timer was stopped automatically after ${formatHours(autoStopAfter)}. If you stopped working earlier, open the entry in History and subtract the extra time.`);
      }
    } catch (error) {
      if (needsReload(error)) window.location.reload();
    }
  }

  function renderTimer(state) {
    const entry = state.running ? state.entry : null;
    if (state.server_time) clockSkewMs = Date.parse(state.server_time) - Date.now();
    running = entry ? { taskId: entry.task_id, startedMs: Date.parse(entry.started_at) } : null;

    els.runningForm.hidden = !entry;
    els.composer.hidden = !!entry;
    if (entry) {
      els.runningCategory.value = entry.category_name;
      els.runningCategory.setAttribute('aria-label', `Running category ${entry.category_name}`);
      els.runningTask.value = entry.task_name;
      els.runningTask.setAttribute('aria-label', `Running task ${entry.task_name}`);
    }
    els.status.textContent = entry ? 'A timer is running.' : 'What are you working on?';
    tick();
  }

  // ---------------------------------------------------------------------
  // History (same markup as templates/partials/time_tree.php)
  // ---------------------------------------------------------------------

  const hiddenInputs = (fields) => Object.entries({ _csrf: csrf, ...fields })
    .map(([name, value]) => `<input type="hidden" name="${esc(name)}" value="${esc(value)}">`).join('');

  function renderHistory(data) {
    const tree = els.historyTree;
    // Keep what the user had expanded (categories render open, tasks closed).
    const closedCategories = new Set(Array.from(tree.querySelectorAll('details.tree-category:not([open])'), (n) => n.dataset.categoryId));
    const openTasks = new Set(Array.from(tree.querySelectorAll('details.tree-task[open]'), (n) => n.dataset.taskId));

    els.historyTotal.innerHTML = `Last ${esc(data.range)} · <strong>${esc(formatHours(data.total_seconds))}</strong> tracked`;

    if (!data.categories.length) {
      tree.innerHTML = `<p class="muted tree-empty">No completed entries in the last ${esc(data.range)}.</p>`;
      return;
    }

    const total = Math.max(1, data.total_seconds);
    const bar = (seconds) => {
      const pct = Math.round((seconds / total) * 1000) / 10;
      return `<span class="tree-bar" aria-hidden="true"><span style="width:${pct}%"></span></span><span class="tree-pct">${pct}%</span>`;
    };
    const runningTaskId = running ? running.taskId : 0;
    const resumeForms = new Set();
    const resumeCell = (task) => {
      if (task.id === runningTaskId) {
        return '<span class="tree-action"><span class="badge-running">Running</span></span>';
      }
      resumeForms.add(task.id);
      return `<span class="tree-action"><button type="submit" form="resume-task-${task.id}" class="btn-resume" title="Start a new timer for ${esc(task.name)}">`
        + '<svg viewBox="0 0 16 16" aria-hidden="true"><path d="M5 3.5v9l7-4.5z" fill="currentColor"/></svg>Resume</button></span>';
    };
    const spacer = '<span class="tree-action" aria-hidden="true"></span>';

    let html = '<div class="time-tree has-actions">';
    for (const category of data.categories) {
      html += `<details class="tree-node tree-category" data-category-id="${category.id}"${closedCategories.has(String(category.id)) ? '' : ' open'}>`
        + `<summary><span class="tree-label">${esc(category.name)}</span>${bar(category.seconds)}`
        + `<span class="tree-dur">${esc(formatHours(category.seconds))}</span>${spacer}</summary>`
        + '<div class="tree-children">';
      for (const task of category.tasks) {
        const count = task.entries.length;
        html += `<details class="tree-node tree-task" data-task-id="${task.id}"${openTasks.has(String(task.id)) ? ' open' : ''}>`
          + `<summary><span class="tree-label">${esc(task.name)} <small class="tree-count">${count} ${count === 1 ? 'entry' : 'entries'}</small></span>`
          + `${bar(task.seconds)}<span class="tree-dur">${esc(formatHours(task.seconds))}</span>${resumeCell(task)}</summary>`
          + `<ul class="tree-items">${task.entries.map(renderEntry).join('')}</ul></details>`;
      }
      html += '</div></details>';
    }
    for (const taskId of resumeForms) {
      html += `<form id="resume-task-${taskId}" method="post" action="${esc(appBase)}/timer/resume" hidden>${hiddenInputs({ task_id: taskId, range })}</form>`;
    }
    html += '</div>';
    tree.innerHTML = html;
  }

  function renderEntry(entry) {
    const id = entry.id;
    const start = Date.parse(entry.started_at);
    const end = entry.ended_at === null ? null : Date.parse(entry.ended_at);
    let endText = 'running';
    if (end !== null) endText = fmtDate(start) === fmtDate(end) ? fmtTime(end) : fmtShort(end);
    const fullRange = `${fmtDateTime(start)} → ${end === null ? 'running' : fmtDateTime(end)}`;
    const clipped = entry.seconds_in_range;
    const full = entry.duration_seconds;

    let html = `<li class="tree-item" id="entry-${id}"${end === null ? '' : ` data-ended-at="${end / 1000}"`}><div class="tree-row">`
      + `<span class="tree-label" title="${esc(fullRange)}">${esc(fmtShort(start))} → ${esc(endText)}</span>`
      + `<span class="tree-dur">${esc(formatDuration(clipped))}`
      + (clipped < full ? ` <small class="tree-partial" title="Only the part inside this range is counted">of ${esc(formatHours(full))}</small>` : '')
      + '</span>';
    if (end !== null) {
      html += `<form method="post" action="${esc(appBase)}/entries/trim" class="entry-trim-form">${hiddenInputs({ entry_id: id, range })}`;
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
    if (end !== null) {
      html += `<div id="entry-detail-${id}" class="entry-detail-wrap" hidden>`
        + `<form method="post" action="${esc(appBase)}/entries/update" class="entry-detail-form">${hiddenInputs({ entry_id: id, range })}`
        + `<label class="sr-only" for="entry-start-${id}">Start date and time</label>`
        + `<input id="entry-start-${id}" type="datetime-local" name="started_at" value="${esc(fmtInput(start))}" required>`
        + `<label class="sr-only" for="entry-end-${id}">End date and time</label>`
        + `<input id="entry-end-${id}" type="datetime-local" name="ended_at" value="${esc(fmtInput(end))}" required>`
        + '<button type="submit">Save</button></form>'
        + `<form method="post" action="${esc(appBase)}/entries/delete" class="entry-delete-form" data-confirm="Delete this time entry?">${hiddenInputs({ entry_id: id, range })}`
        + '<button class="danger" type="submit">Delete</button></form>'
        + '</div>';
    }
    return `${html}</li>`;
  }

  // ---------------------------------------------------------------------
  // Task suggestions (timer composer) and the manual-entry task list
  // ---------------------------------------------------------------------

  function renderTaskOptions(tasks, categories) {
    document.dispatchEvent(new CustomEvent('hourflint:composer-source', {
      detail: {
        categories: categories.map((c) => ({ id: c.id, name: c.name })),
        tasks: tasks.map((t) => ({ id: t.id, name: t.name, category_id: t.category_id, category_name: t.category_name })),
      },
    }));

    // Grouped by category, both most recently used first (as on page load).
    const select = els.manualTask;
    const selected = select.value;
    const byCategory = new Map(categories.map((c) => [c.id, []]));
    tasks.forEach((t) => byCategory.get(t.category_id)?.push(t));
    let html = '<option value="">Task…</option>';
    for (const category of categories) {
      for (const task of byCategory.get(category.id)) {
        html += `<option value="${task.id}">${esc(category.name)} / ${esc(task.name)}</option>`;
      }
    }
    select.innerHTML = html;
    select.value = selected;
    if (select.value !== selected) select.value = '';
  }

  // ---------------------------------------------------------------------
  // Loading and actions
  // ---------------------------------------------------------------------

  async function refresh({ timer = false, history = false, options = false }) {
    const [timerState, historyData, tasks, categories] = await Promise.all([
      timer ? api('GET', '/timer') : null,
      history ? api('GET', `/history?range=${encodeURIComponent(range)}`) : null,
      options ? api('GET', '/tasks?sort=recent') : null,
      options ? api('GET', '/categories?sort=recent') : null,
    ]);
    if (timerState) renderTimer(timerState); // first: history shows which task is running
    if (historyData) renderHistory(historyData);
    if (tasks && categories) renderTaskOptions(tasks.tasks, categories.categories);
    return { timer: timerState, history: historyData };
  }

  let busy = false;
  async function run(controls, action) {
    if (busy) return;
    busy = true;
    root.setAttribute('aria-busy', 'true');
    const disabled = controls.filter((node) => node && !node.disabled);
    disabled.forEach((node) => { node.disabled = true; });
    try {
      await action();
    } catch (error) {
      if (needsReload(error)) {
        window.location.reload();
        return;
      }
      flash('error', error.message);
    } finally {
      busy = false;
      root.removeAttribute('aria-busy');
      disabled.forEach((node) => { node.disabled = false; });
    }
  }

  const field = (form, name) => form.elements.namedItem(name);

  async function startTimer(body) {
    const state = await api('POST', '/timer/start', body);
    flash('', '');
    renderTimer(state);
    await refresh({ history: true, options: true });
    els.runningForm.querySelector('button[type="submit"]')?.focus();
  }

  const actions = {
    composer: (form) => {
      const taskId = parseInt(field(form, 'task_id').value || '0', 10);
      const body = taskId > 0
        ? { task_id: taskId }
        : { category_name: field(form, 'category_name').value.trim(), task_name: field(form, 'task_name').value.trim() };
      return startTimer(body).then(() => form.dispatchEvent(new CustomEvent('hourflint:composer-reset')));
    },

    stop: async () => {
      const state = await api('POST', '/timer/stop');
      flash('', '');
      renderTimer(state);
      await refresh({ history: true });
      root.querySelector('[data-combobox-input="category"]')?.focus();
    },

    resume: (form) => startTimer({ task_id: parseInt(field(form, 'task_id').value, 10) }),

    trim: async (form, submitter) => {
      const minutes = parseInt(submitter?.value || '0', 10);
      const entryId = field(form, 'entry_id').value;
      const endedAt = parseInt(form.closest('.tree-item')?.dataset.endedAt || '0', 10);
      if (!(minutes > 0) || !(endedAt > 0)) return;
      await api('PATCH', `/entries/${entryId}`, { ended_at: endedAt - minutes * 60 });
      await refresh({ history: true });
      flash('success', `Subtracted ${minutes === 60 ? '1 hour' : `${minutes} minute${minutes === 1 ? '' : 's'}`}.`);
      // Stay on the same entry so another click trims again.
      const again = document.querySelector(`#entry-${entryId} .btn-trim[value="${minutes}"]:not(:disabled)`)
        || document.querySelector(`#entry-${entryId} .btn-trim:not(:disabled)`);
      again?.focus();
    },

    update: async (form) => {
      const startedAt = localInputToIso(field(form, 'started_at').value);
      const endedAt = localInputToIso(field(form, 'ended_at').value);
      if (!startedAt || !endedAt) throw new ApiError(422, 'invalid', 'Enter a start and an end date and time.');
      await api('PATCH', `/entries/${field(form, 'entry_id').value}`, { started_at: startedAt, ended_at: endedAt });
      await refresh({ history: true });
      flash('success', 'Entry updated.');
    },

    remove: async (form) => {
      await api('DELETE', `/entries/${field(form, 'entry_id').value}`);
      await refresh({ history: true });
      flash('success', 'Entry deleted.');
    },

    create: async (form) => {
      const startedAt = localInputToIso(field(form, 'started_at').value);
      const endedAt = localInputToIso(field(form, 'ended_at').value);
      if (!startedAt || !endedAt) throw new ApiError(422, 'invalid', 'Enter a start and an end date and time.');
      await api('POST', '/entries', { task_id: parseInt(field(form, 'task_id').value, 10), started_at: startedAt, ended_at: endedAt });
      field(form, 'started_at').value = '';
      field(form, 'ended_at').value = '';
      await refresh({ history: true, options: true });
      flash('success', 'Entry added.');
    },
  };

  function actionFor(form) {
    if (form.matches('[data-timer-composer]')) return actions.composer;
    if (form.matches('[data-timer-running]')) return actions.stop;
    if (form.id.startsWith('resume-task-')) return actions.resume;
    if (form.matches('.entry-trim-form')) return actions.trim;
    if (form.matches('.entry-detail-form')) return actions.update;
    if (form.matches('.entry-delete-form')) return actions.remove;
    if (form.matches('[data-manual-entry]')) return actions.create;
    return null;
  }

  // app.js runs first: it confirms deletes (capture phase) and settles the
  // composer's selected task ids on submit.
  root.addEventListener('submit', (event) => {
    const form = event.target;
    if (event.defaultPrevented || !(form instanceof HTMLFormElement)) return;
    const action = actionFor(form);
    if (!action) return;
    event.preventDefault();
    const submitter = event.submitter || null;
    run([...form.querySelectorAll('button'), submitter], () => action(form, submitter));
  });

  // History range: swap the tree in place and remember the choice.
  root.addEventListener('click', (event) => {
    const link = event.target instanceof Element ? event.target.closest('[data-history-range]') : null;
    if (!link || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    event.preventDefault();
    const next = link.dataset.historyRange;
    run([], async () => {
      const [historyData] = await Promise.all([
        api('GET', `/history?range=${encodeURIComponent(next)}`),
        api('PATCH', '/me', { history_range: next }),
      ]);
      range = next;
      root.dataset.range = next;
      renderHistory(historyData);
      els.rangeLinks.forEach((node) => {
        const active = node === link;
        node.classList.toggle('active', active);
        if (active) node.setAttribute('aria-current', 'page');
        else node.removeAttribute('aria-current');
      });
      root.querySelectorAll('input[type="hidden"][name="range"]').forEach((input) => { input.value = next; });
      window.history.replaceState(null, '', link.href);
    });
  });

  tick();
  window.setInterval(tick, 1000);
  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible') tick();
  });
})();
