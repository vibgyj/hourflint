// Dashboard: sends timer and entry actions to /api/v1 and updates the page in
// place, instead of a form post and a full reload for every click.
//
// The server renders the page first (and it still works without JavaScript);
// this script takes over its forms. Shared helpers live in hourflint.js.
(() => {
  'use strict';

  const root = document.querySelector('[data-dashboard]');
  const H = window.Hourflint;
  if (!root || !H || !window.fetch || !window.Intl) return;

  const apiBase = root.dataset.api || '/api/v1';
  const appBase = apiBase.replace(/\/api\/v1$/, '');
  const api = H.createApi(apiBase);
  const fmt = H.timeFormatter(root.dataset.timezone || 'UTC');
  const autoStopAfter = parseInt(root.dataset.autoStopAfter || '0', 10);
  let range = root.dataset.range || '24h';
  let activityPeriod = root.querySelector('[data-activity]')?.dataset.period || 'last';

  const els = {
    status: root.querySelector('[data-timer-status]'),
    runningForm: root.querySelector('[data-timer-running]'),
    runningCategory: root.querySelector('[data-running-category]'),
    runningTask: root.querySelector('[data-running-task]'),
    elapsed: root.querySelector('[data-elapsed]'),
    composer: root.querySelector('[data-timer-composer]'),
    activity: root.querySelector('[data-activity]'),
    historyTotal: root.querySelector('[data-history-total]'),
    historyTree: root.querySelector('[data-history-tree]'),
    rangeLinks: Array.from(root.querySelectorAll('[data-history-range]')),
    manualTask: root.querySelector('[data-manual-task]'),
  };
  const flash = H.createFlash(root.querySelector('[data-dashboard-flash]'));
  const { pad, esc, formatHours } = H;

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
      if (H.needsReload(error)) window.location.reload();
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
  // History, task suggestions and the manual-entry task list
  // ---------------------------------------------------------------------

  function renderHistory(data) {
    els.historyTotal.innerHTML = `Last ${esc(data.range)} · <strong>${esc(formatHours(data.total_seconds))}</strong> tracked`;
    H.renderTree(els.historyTree, data, {
      fmt,
      withItems: true,
      editable: true,
      resume: true,
      runningTaskId: running ? running.taskId : 0,
      emptyText: `No completed entries in the last ${data.range}.`,
      appBase,
      range,
    });
  }

  function renderActivity(data) {
    activityPeriod = data.period;
    H.renderActivity(els.activity, data, (period) => `${appBase}/?activity=${period}`);
  }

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
    const [timerState, historyData, activity, tasks, categories] = await Promise.all([
      timer ? api('GET', '/timer') : null,
      history ? api('GET', `/history?range=${encodeURIComponent(range)}`) : null,
      // The map is extra: if it fails, keep the old one and update the rest.
      history ? H.fetchActivity(api, activityPeriod).catch((error) => {
        if (H.needsReload(error)) throw error;
        return null;
      }) : null,
      options ? api('GET', '/tasks?sort=recent') : null,
      options ? api('GET', '/categories?sort=recent') : null,
    ]);
    if (timerState) renderTimer(timerState); // first: history shows which task is running
    if (historyData) renderHistory(historyData);
    if (activity) renderActivity(activity);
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
      if (H.needsReload(error)) {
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
  const timesFrom = (form) => {
    const startedAt = fmt.inputToIso(field(form, 'started_at').value);
    const endedAt = fmt.inputToIso(field(form, 'ended_at').value);
    if (!startedAt || !endedAt) throw new H.ApiError(422, 'invalid', 'Enter a start and an end date and time.');
    return { started_at: startedAt, ended_at: endedAt };
  };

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
      await api('PATCH', `/entries/${field(form, 'entry_id').value}`, timesFrom(form));
      await refresh({ history: true });
      flash('success', 'Entry updated.');
    },

    remove: async (form) => {
      await api('DELETE', `/entries/${field(form, 'entry_id').value}`);
      await refresh({ history: true });
      flash('success', 'Entry deleted.');
    },

    create: async (form) => {
      await api('POST', '/entries', { task_id: parseInt(field(form, 'task_id').value, 10), ...timesFrom(form) });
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

  H.initActivity(els.activity, (period) => run([], async () => {
    renderActivity(await H.fetchActivity(api, period));
    flash('', '');
  }));

  tick();
  window.setInterval(tick, 1000);
  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible') tick();
  });
})();
