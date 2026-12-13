// Reports: the filter form loads GET /api/v1/reports and redraws the page in
// place, instead of a full page load for every change. Without JavaScript the
// form is a plain GET form. Shared helpers live in hourflint.js.
(() => {
  'use strict';

  const root = document.querySelector('[data-reports]');
  const H = window.Hourflint;
  if (!root || !H || !window.fetch || !window.Intl) return;

  const api = H.createApi(root.dataset.api || '/api/v1');
  const timezone = root.dataset.timezone || 'UTC';
  const fmt = H.timeFormatter(timezone);
  const flash = H.createFlash(root.querySelector('[data-reports-flash]'));
  const { esc, formatHours, percent } = H;

  const form = root.querySelector('[data-report-filters]');
  const els = {
    window: root.querySelector('[data-report-window]'),
    total: root.querySelector('[data-report-total]'),
    overall: root.querySelector('[data-report-overall]'),
    per: root.querySelector('[data-report-per]'),
    periods: root.querySelector('[data-report-periods]'),
    buckets: root.querySelector('[data-report-buckets]'),
    start: form.querySelector('input[name="start"]'),
    category: form.querySelector('[data-report-category]'),
    task: form.querySelector('[data-report-task]'),
    activity: root.querySelector('[data-activity]'),
    activityInput: form.querySelector('[data-activity-input]'),
  };
  // Mirrors ReportService::RANGES (aggregates longer than the range are off).
  const RANGE_SECONDS = { '24h': 86400, '7d': 604800, '30d': 2592000 };

  // ---------------------------------------------------------------------
  // Rendering (same markup as templates/reports.php)
  // ---------------------------------------------------------------------

  function render(report) {
    const start = Date.parse(report.start);
    const end = Date.parse(report.end);
    const total = report.overall.total_seconds;

    els.window.textContent = `${fmt.long(start)} → ${fmt.long(end)} (${timezone})`;
    els.total.innerHTML = `<strong>${esc(formatHours(total))}</strong>`;
    H.renderTree(els.overall, report.overall, { fmt, withItems: true, emptyText: 'No tracked time in this range.' });

    els.per.textContent = `Per ${report.aggregate}`;
    const count = report.buckets.length;
    els.periods.textContent = `${count} ${count === 1 ? 'period' : 'periods'}`;

    if (total === 0) {
      els.buckets.innerHTML = '<p class="muted tree-empty">No tracked time in this range.</p>';
      return;
    }
    const label = (bucket) => {
      const from = Date.parse(bucket.start);
      if (report.aggregate === '24h') return fmt.short(from);
      return `${fmt.day(from)} – ${fmt.day(Date.parse(bucket.end) - 1000)}`;
    };
    let html = '<div class="bucket-list">';
    for (const bucket of report.buckets) {
      const seconds = bucket.total_seconds;
      if (seconds === 0) {
        html += `<div class="bucket bucket-empty"><div class="tree-row"><span class="tree-label">${esc(label(bucket))}</span><span class="tree-dur muted">—</span></div></div>`;
        continue;
      }
      const pct = percent(seconds, Math.max(1, total));
      html += '<details class="bucket" open><summary>'
        + `<span class="tree-label">${esc(label(bucket))}</span>`
        + `<span class="tree-bar" aria-hidden="true"><span style="width:${pct}%"></span></span>`
        + `<span class="tree-pct">${pct}%</span>`
        + `<span class="tree-dur">${esc(formatHours(seconds))}</span>`
        + `</summary>${H.treeHtml(bucket, { fmt, withItems: false })}</details>`;
    }
    els.buckets.innerHTML = `${html}</div>`;
  }

  // Bring the filters in line with what the server used (it may clamp the
  // aggregate or pick the default start).
  function syncFilters(report) {
    form.querySelectorAll('input[name="aggregate"]').forEach((input) => {
      const tooBig = RANGE_SECONDS[input.value] > RANGE_SECONDS[report.range];
      input.disabled = tooBig;
      input.checked = input.value === report.aggregate;
      input.closest('[data-aggregate-option]')?.classList.toggle('disabled', tooBig);
    });
    form.querySelectorAll('input[name="range"]').forEach((input) => { input.checked = input.value === report.range; });
    const startValue = report.start.slice(0, 16); // local Y-m-d\TH:i of an ISO time with offset
    els.start.disabled = false;
    els.start.value = startValue;
    els.start.defaultValue = startValue;
    els.start.toggleAttribute('data-default-start', report.start_defaulted);
  }

  // ---------------------------------------------------------------------
  // Loading
  // ---------------------------------------------------------------------

  // The map follows the category and task filters, but has its own period.
  const activityFilters = () => ({ category_id: els.category.value, task_id: els.task.value });
  const activityQuery = () => new URLSearchParams({ ...activityFilters(), period: els.activityInput.value }).toString();
  let shownActivity = activityQuery();
  let shownPeriod = els.activityInput.value;

  // The filters as a query. An untouched default start is left out, so it
  // stays a default and follows the range instead of becoming a fixed date.
  function filterParams() {
    const params = new URLSearchParams();
    for (const [name, value] of new FormData(form)) {
      if (value !== '') params.set(name, String(value));
    }
    if (els.start.hasAttribute('data-default-start') && els.start.value === els.start.defaultValue) params.delete('start');
    if (params.get('activity') === 'last') params.delete('activity');
    return params;
  }

  const periodUrl = (period) => {
    const params = filterParams();
    params.set('activity', period);
    return `${window.location.pathname}?${params}`;
  };

  function syncUrl() {
    const shown = filterParams().toString();
    window.history.replaceState(null, '', `${window.location.pathname}${shown ? `?${shown}` : ''}`);
    els.activity.querySelectorAll('[data-activity-period]').forEach((link) => { link.href = periodUrl(link.dataset.activityPeriod); });
  }

  // Separate from the report, so a problem with the map never holds it up.
  // Returns an error message, or '' when the map is up to date.
  let latestActivity = 0;
  async function loadActivity() {
    const request = ++latestActivity;
    if (activityQuery() === shownActivity) return '';
    try {
      const activity = await H.fetchActivity(api, els.activityInput.value, activityFilters());
      if (request !== latestActivity) return '';
      els.activityInput.value = activity.period;
      shownPeriod = activity.period;
      shownActivity = activityQuery();
      H.renderActivity(els.activity, activity, periodUrl);
      return '';
    } catch (error) {
      if (request !== latestActivity) return '';
      if (H.needsReload(error)) {
        window.location.reload();
        return '';
      }
      els.activityInput.value = shownPeriod;
      return `The activity map was not updated. ${error.message}`;
    }
  }

  let latest = 0;
  async function load() {
    const query = filterParams().toString();
    const request = ++latest;
    const mapUpdate = loadActivity();
    root.setAttribute('aria-busy', 'true');
    try {
      const report = await api('GET', `/reports${query ? `?${query}` : ''}`);
      if (request !== latest) return; // a newer change is on its way
      flash('', '');
      render(report);
      // The address shows what the server used (it may clamp the aggregate).
      syncFilters(report);
      syncUrl();
      mapUpdate.then((problem) => {
        if (request !== latest) return;
        syncUrl();
        if (problem) flash('error', problem);
      });
    } catch (error) {
      if (request !== latest) return;
      if (H.needsReload(error)) {
        window.location.reload();
        return;
      }
      els.start.disabled = false;
      flash('error', error.message);
    } finally {
      if (request === latest) root.removeAttribute('aria-busy');
    }
  }

  // The task list follows the category. Groups are taken out rather than
  // hidden, because Safari still shows hidden options.
  const taskGroups = Array.from(els.task.querySelectorAll('optgroup'));
  function syncTasks() {
    const categoryId = els.category.value;
    const selected = els.task.value;
    taskGroups.forEach((group) => group.remove());
    els.task.append(...taskGroups.filter((group) => !categoryId || group.dataset.categoryId === categoryId));
    els.task.value = selected;
    if (els.task.value !== selected) els.task.value = '';
  }
  // Capture phase: runs before app.js submits the form for this change.
  form.addEventListener('change', (event) => {
    if (event.target === els.category) syncTasks();
  }, true);
  syncTasks();

  H.initActivity(els.activity, async (period) => {
    els.activityInput.value = period;
    const problem = await loadActivity();
    syncUrl();
    flash(problem ? 'error' : '', problem);
  });

  form.addEventListener('submit', (event) => {
    event.preventDefault();
    load();
  });
})();
