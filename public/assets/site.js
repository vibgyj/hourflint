/*
 * Hourflint landing page: the animated hero demo.
 *
 * A scripted walk through a scaled-down copy of the real dashboard, behaving
 * the way the app does:
 *   1. type a category (the suggestion list offers a match) and a new task
 *   2. Start: the composer turns into the running state with a live clock
 *   3. Stop: the new task appears in History with its first entry
 *   4. Resume an earlier task: it shows the green "Running" badge
 *   5. open Reports
 * The clock runs in real time. Everything pauses while the demo is off screen
 * or the tab is hidden. With prefers-reduced-motion the static markup (the
 * idle dashboard) is left as is.
 */
(function () {
  'use strict';

  const demo = document.querySelector('[data-demo]');
  if (!demo) return;
  if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;

  const $ = (selector, root = demo) => root.querySelector(selector);
  const cursor = $('[data-demo-cursor]');
  const composer = $('[data-demo-composer]');
  const fields = {
    category: $('[data-demo-field="category"]'),
    task: $('[data-demo-field="task"]'),
  };
  const startBtn = $('[data-demo-start]');
  const stopBtn = $('[data-demo-stop]');
  const clock = $('[data-demo-clock]');
  const sub = $('[data-demo-sub]');
  const history = $('[data-demo-history]');
  const tabs = {
    track: $('[data-demo-tab="track"]'),
    reports: $('[data-demo-tab="reports"]'),
  };
  const views = {
    track: $('[data-demo-view="track"]'),
    reports: $('[data-demo-view="reports"]'),
  };
  const steps = Array.from(document.querySelectorAll('[data-demo-steps] li'));
  const initialHistory = history.innerHTML;
  const resumePillHtml = ($('[data-demo-resume]') || { outerHTML: '' }).outerHTML;

  // Only advance while visible on screen and in a visible tab.
  let onScreen = true;
  if ('IntersectionObserver' in window) {
    new IntersectionObserver((entries) => {
      onScreen = entries[0].isIntersecting;
    }, { threshold: 0.15 }).observe(demo);
  }
  const active = () => onScreen && !document.hidden;

  /** Waits ms of *active* time (requestAnimationFrame also pauses in background tabs). */
  function sleep(ms) {
    return new Promise((resolve) => {
      let left = ms;
      let last = performance.now();
      function tick(now) {
        if (active()) left -= now - last;
        last = now;
        if (left <= 0) resolve();
        else requestAnimationFrame(tick);
      }
      requestAnimationFrame(tick);
    });
  }

  const setStep = (index) => steps.forEach((step, i) => step.classList.toggle('is-active', i === index));
  const pad = (n) => String(n).padStart(2, '0');
  const formatClock = (s) => `${pad(Math.floor(s / 3600))}:${pad(Math.floor((s % 3600) / 60))}:${pad(Math.floor(s % 60))}`;

  // --- Cursor -------------------------------------------------------------

  async function moveTo(element) {
    const box = demo.getBoundingClientRect();
    const target = element.getBoundingClientRect();
    const x = target.left - box.left + Math.min(target.width * 0.55, target.width - 6);
    const y = target.top - box.top + target.height * 0.55;
    cursor.style.transform = `translate(${x}px, ${y}px)`;
    await sleep(800);
  }

  async function click(element) {
    cursor.classList.remove('is-clicking');
    void cursor.offsetWidth; // restart the ripple animation
    cursor.classList.add('is-clicking');
    element.classList.add('is-pressed');
    await sleep(160);
    element.classList.remove('is-pressed');
    await sleep(140);
  }

  // --- Composer (mirrors the combobox inputs on the dashboard) -------------

  function setField(field, text) {
    $('.d-value', field).textContent = text;
    field.classList.toggle('has-value', text !== '');
  }

  function focusField(field) {
    Object.values(fields).forEach((f) => f.classList.toggle('is-focused', f === field));
  }

  function suggest(field, options) {
    const list = $('[data-demo-suggest]', field);
    list.innerHTML = '';
    options.forEach((name) => {
      const li = document.createElement('li');
      li.textContent = name;
      list.append(li);
    });
    list.hidden = options.length === 0;
    return list;
  }

  /** Types text; known names (substring match, like the app) show as suggestions. */
  async function type(field, text, known) {
    focusField(field);
    for (let i = 1; i <= text.length; i++) {
      const typed = text.slice(0, i);
      setField(field, typed);
      suggest(field, known.filter((name) => name.toLowerCase().includes(typed.toLowerCase())));
      await sleep(60 + Math.random() * 70);
    }
  }

  // --- Timer (real time, like data-elapsed on the dashboard) --------------

  let timer = null;

  function showRunning(category, task) {
    focusField(null);
    setField(fields.category, category);
    setField(fields.task, task);
    composer.classList.add('is-running');
    sub.textContent = 'A timer is running.';
    const started = performance.now();
    let elapsed = 0;
    let last = started;
    clock.textContent = formatClock(0);
    const state = { stopped: false };
    function tick(now) {
      if (state.stopped) return;
      if (active()) elapsed += now - last;
      last = now;
      clock.textContent = formatClock(Math.floor(elapsed / 1000));
      requestAnimationFrame(tick);
    }
    requestAnimationFrame(tick);
    timer = state;
  }

  function showIdle() {
    if (timer) timer.stopped = true;
    timer = null;
    composer.classList.remove('is-running');
    setField(fields.category, '');
    setField(fields.task, '');
    sub.textContent = 'What are you working on?';
  }

  // --- History tree -------------------------------------------------------

  function taskRow(key) {
    return $(`[data-demo-task="${key}"]`, history);
  }

  function setEntries(row, count) {
    row.dataset.entries = String(count);
    $('.d-count', row).textContent = `${count} ${count === 1 ? 'entry' : 'entries'}`;
  }

  function setRunningBadge(row, running) {
    $('.d-act', row).innerHTML = running ? '<span class="d-badge-running">Running</span>' : resumePillHtml;
  }

  /** A task created by the composer joins its category with its first entry (under a minute: 0h 00m). */
  function addTask(category, key, name) {
    const cat = $(`[data-demo-cat="${category}"] .d-children`, history);
    const template = cat.firstElementChild.cloneNode(true);
    template.dataset.demoTask = key;
    template.classList.add('d-task-new');
    const label = $('.d-label', template);
    label.innerHTML = '<i class="d-chev"></i>';
    label.append(name + ' ', Object.assign(document.createElement('small'), { className: 'd-count' }));
    $('.d-bar > span', template).style.width = '0%';
    $('.d-pct', template).textContent = '0%';
    $('.d-dur', template).textContent = '0h 00m';
    setEntries(template, 1);
    setRunningBadge(template, false);
    cat.append(template);

    // The report's "Whole range" tree lists it too.
    const reportCat = $(`[data-demo-report-cat="${category}"] .d-children`, views.reports);
    if (reportCat && reportCat.firstElementChild) {
      const row = reportCat.firstElementChild.cloneNode(true);
      row.dataset.demoAdded = '';
      $('.d-label', row).innerHTML = '<i class="d-chev"></i>';
      $('.d-label', row).append(name);
      $('.d-bar > span', row).style.width = '0%';
      $('.d-pct', row).textContent = '0%';
      $('.d-dur', row).textContent = '0h 00m';
      reportCat.append(row);
    }
    return template;
  }

  // --- Views --------------------------------------------------------------

  function showView(name) {
    Object.entries(views).forEach(([key, view]) => { view.hidden = key !== name; });
    Object.entries(tabs).forEach(([key, tab]) => tab.classList.toggle('is-active', key === name));
  }

  function reset() {
    showIdle();
    focusField(null);
    demo.querySelectorAll('[data-demo-suggest]').forEach((list) => { list.hidden = true; });
    history.innerHTML = initialHistory;
    views.reports.querySelectorAll('[data-demo-added]').forEach((row) => row.remove());
    showView('track');
    setStep(0);
  }

  // --- The script ---------------------------------------------------------

  async function play() {
    reset();
    await sleep(700);

    // 1. Create a task: pick a suggested category, type a new task name.
    setStep(0);
    await moveTo(fields.category);
    await click(fields.category);
    await type(fields.category, 'Cl', ['Admin', 'Client work', 'Product']);
    const option = $('[data-demo-suggest] li', fields.category);
    if (option) {
      await moveTo(option);
      await click(option);
    }
    setField(fields.category, 'Client work');
    suggest(fields.category, []);
    await sleep(200);
    await moveTo(fields.task);
    await click(fields.task);
    await type(fields.task, 'Pricing page', ['Landing page']);
    suggest(fields.task, []);
    await sleep(300);

    // 2. Start.
    setStep(1);
    await moveTo(startBtn);
    await click(startBtn);
    showRunning('Client work', 'Pricing page');
    await sleep(500);
    await moveTo(clock);
    await sleep(3800);

    // 3. Stop: the new task shows up in History.
    setStep(2);
    await moveTo(stopBtn);
    await click(stopBtn);
    showIdle();
    addTask('Client work', 'pricing', 'Pricing page');
    await sleep(1300);

    // 4. Resume an earlier task.
    setStep(3);
    const review = taskRow('review');
    const resume = review && $('[data-demo-resume]', review);
    if (resume) {
      await moveTo(resume);
      await click(resume);
      showRunning('Product', 'Code review');
      setRunningBadge(review, true);
      await sleep(3200);
      await moveTo(stopBtn);
      await click(stopBtn);
      showIdle();
      setRunningBadge(review, false);
      setEntries(review, Number(review.dataset.entries) + 1);
      await sleep(1100);
    }

    // 5. Check reports.
    setStep(4);
    await moveTo(tabs.reports);
    await click(tabs.reports);
    showView('reports');
    await sleep(700);
    await moveTo($('.d-report-grid', views.reports));
    await sleep(4200);

    await moveTo(tabs.track);
    await click(tabs.track);
  }

  // --- Stable height -------------------------------------------------------

  /**
   * The views differ in height (and the script adds a task row), which made
   * the box, and with it the whole hero, jump between steps. Measure the
   * tallest state at the current width and keep the box at that height.
   */
  const app = $('.demo-app');
  function lockHeight() {
    const hidden = { track: views.track.hidden, reports: views.reports.hidden };
    const extras = [
      [$('[data-demo-cat] .d-children', history), $('[data-demo-task]', history)],
      [$('[data-demo-report-cat] .d-children', views.reports), $('[data-demo-report-cat] .d-children > .d-row', views.reports)],
    ].filter(([parent, row]) => parent && row).map(([parent, row]) => parent.appendChild(row.cloneNode(true)));

    app.style.minHeight = '0px';
    let tallest = 0;
    for (const name of Object.keys(views)) {
      Object.entries(views).forEach(([key, view]) => { view.hidden = key !== name; });
      tallest = Math.max(tallest, app.offsetHeight);
    }

    extras.forEach((row) => row.remove());
    Object.entries(views).forEach(([key, view]) => { view.hidden = hidden[key]; });
    app.style.minHeight = `${Math.ceil(tallest)}px`;
  }

  lockHeight();
  let resizeTimer = 0;
  window.addEventListener('resize', () => {
    clearTimeout(resizeTimer);
    resizeTimer = setTimeout(lockHeight, 150);
  });

  async function loop() {
    demo.classList.add('is-playing');
    // eslint-disable-next-line no-constant-condition
    while (true) {
      try {
        await play();
      } catch (error) {
        // Never let a demo glitch break the page; just stop animating.
        console.error(error);
        demo.classList.remove('is-playing');
        return;
      }
    }
  }

  loop();
})();
