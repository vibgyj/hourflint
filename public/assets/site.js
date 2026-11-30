/*
 * Hourflint landing page: the animated hero demo.
 *
 * A scripted loop over a miniature copy of the app: type a category and task,
 * start, stop, resume an earlier task, then open the weekly report. A fake
 * cursor moves to each control. Time only advances while the demo is on screen
 * and the tab is visible. With prefers-reduced-motion the static markup (a
 * running timer and recent entries) is left as is.
 */
(function () {
  'use strict';

  const demo = document.querySelector('[data-demo]');
  if (!demo) return;
  if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;

  const $ = (selector) => demo.querySelector(selector);
  const cursor = $('[data-demo-cursor]');
  const fields = {
    category: $('[data-demo-field="category"]'),
    task: $('[data-demo-field="task"]'),
  };
  const startBtn = $('[data-demo-start]');
  const running = $('[data-demo-running]');
  const runCat = $('[data-demo-run-cat]');
  const runTask = $('[data-demo-run-task]');
  const clock = $('[data-demo-clock]');
  const stopBtn = $('[data-demo-stop]');
  const history = $('[data-demo-history]');
  const tabs = {
    track: $('[data-demo-tab="track"]'),
    reports: $('[data-demo-tab="reports"]'),
  };
  const views = {
    track: $('[data-demo-view="track"]'),
    reports: $('[data-demo-view="reports"]'),
  };
  const total = $('[data-demo-total]');
  const steps = Array.from(document.querySelectorAll('[data-demo-steps] li'));
  const initialHistory = history.innerHTML;

  // Simulated seconds per real millisecond while a timer runs (~47 min in 2.6 s).
  const TIME_SCALE = 1.09;

  // Only advance while visible on screen and in a visible tab.
  let onScreen = true;
  if ('IntersectionObserver' in window) {
    new IntersectionObserver((entries) => {
      onScreen = entries[0].isIntersecting;
    }, { threshold: 0.15 }).observe(demo);
  }
  const active = () => onScreen && !document.hidden;

  /** Waits ms of *active* time (rAF also pauses in background tabs). */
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

  function setStep(index) {
    steps.forEach((step, i) => step.classList.toggle('is-active', i === index));
  }

  function format(seconds) {
    const h = Math.floor(seconds / 3600);
    const m = Math.floor((seconds % 3600) / 60);
    const s = Math.floor(seconds % 60);
    return [h, m, s].map((n) => String(n).padStart(2, '0')).join(':');
  }

  function formatShort(seconds) {
    const h = Math.floor(seconds / 3600);
    const m = Math.floor((seconds % 3600) / 60);
    return `${h}h ${String(m).padStart(2, '0')}m`;
  }

  // --- Cursor -------------------------------------------------------------

  async function moveTo(element) {
    const box = demo.getBoundingClientRect();
    const target = element.getBoundingClientRect();
    const x = target.left - box.left + Math.min(target.width * 0.55, target.width - 8);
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
    await sleep(120);
  }

  // --- Composer -----------------------------------------------------------

  function setField(field, text) {
    field.querySelector('.demo-value').textContent = text;
    field.classList.toggle('has-value', text !== '');
  }

  function focusField(field) {
    Object.values(fields).forEach((f) => f.classList.toggle('is-focused', f === field));
  }

  async function type(field, text) {
    focusField(field);
    for (let i = 1; i <= text.length; i++) {
      setField(field, text.slice(0, i));
      await sleep(55 + Math.random() * 70);
    }
  }

  // --- Timer --------------------------------------------------------------

  let timer = null;

  function startTimer(category, task, offsetSeconds) {
    runCat.textContent = category;
    runTask.textContent = task;
    running.classList.remove('is-hidden');
    let elapsed = offsetSeconds || 0;
    let last = performance.now();
    clock.textContent = format(elapsed);
    const state = { stopped: false, elapsed: () => elapsed };
    function tick(now) {
      if (state.stopped) return;
      if (active()) elapsed += (now - last) * TIME_SCALE;
      last = now;
      clock.textContent = format(elapsed);
      requestAnimationFrame(tick);
    }
    requestAnimationFrame(tick);
    timer = state;
  }

  function stopTimer() {
    if (!timer) return 0;
    timer.stopped = true;
    const seconds = timer.elapsed();
    timer = null;
    running.classList.add('is-hidden');
    return seconds;
  }

  function addHistoryRow(category, task, seconds) {
    const row = document.createElement('li');
    row.innerHTML = '<span class="demo-row-text"><small></small></span><span class="demo-row-time"></span><span class="demo-resume">▶</span>';
    row.querySelector('small').textContent = category;
    row.querySelector('.demo-row-text').append(task);
    row.querySelector('.demo-row-time').textContent = formatShort(seconds);
    history.prepend(row);
    while (history.children.length > 3) history.lastElementChild.remove();
  }

  // --- Views --------------------------------------------------------------

  function showView(name) {
    Object.entries(views).forEach(([key, view]) => { view.hidden = key !== name; });
    Object.entries(tabs).forEach(([key, tab]) => tab.classList.toggle('is-active', key === name));
  }

  async function countUp(element, minutes, duration) {
    const startTime = performance.now();
    await new Promise((resolve) => {
      function tick(now) {
        const t = Math.min(1, (now - startTime) / duration);
        const eased = 1 - Math.pow(1 - t, 3);
        element.textContent = formatShort(Math.round(minutes * eased) * 60);
        if (t < 1) requestAnimationFrame(tick);
        else resolve();
      }
      requestAnimationFrame(tick);
    });
  }

  function reset() {
    stopTimer();
    running.classList.add('is-hidden');
    setField(fields.category, '');
    setField(fields.task, '');
    focusField(null);
    history.innerHTML = initialHistory;
    views.reports.classList.remove('is-shown');
    showView('track');
    setStep(0);
  }

  // --- The script ---------------------------------------------------------

  async function play() {
    reset();
    await sleep(700);

    setStep(0);
    await moveTo(fields.category);
    await click(fields.category);
    await type(fields.category, 'Client work');
    await sleep(250);
    await moveTo(fields.task);
    await click(fields.task);
    await type(fields.task, 'Landing page');
    await sleep(350);

    setStep(1);
    await moveTo(startBtn);
    await click(startBtn);
    focusField(null);
    setField(fields.category, '');
    setField(fields.task, '');
    startTimer('Client work', 'Landing page', 0);
    await sleep(600);
    await moveTo(clock);
    await sleep(1900);

    setStep(2);
    await moveTo(stopBtn);
    await click(stopBtn);
    addHistoryRow('Client work', 'Landing page', stopTimer());
    await sleep(900);

    setStep(3);
    const resumeRow = history.querySelector('[data-demo-row="code-review"]');
    const resumeBtn = resumeRow && resumeRow.querySelector('[data-demo-resume]');
    if (resumeBtn) {
      await moveTo(resumeBtn);
      await click(resumeBtn);
      resumeRow.classList.add('is-running');
      startTimer('Product', 'Code review', 65 * 60);
      await sleep(2200);
      await moveTo(stopBtn);
      await click(stopBtn);
      const seconds = stopTimer();
      resumeRow.classList.remove('is-running');
      resumeRow.querySelector('[data-demo-row-time]').textContent = formatShort(seconds);
      await sleep(700);
    }

    setStep(4);
    await moveTo(tabs.reports);
    await click(tabs.reports);
    showView('reports');
    // Next frame, so the bars transition from zero height.
    requestAnimationFrame(() => requestAnimationFrame(() => views.reports.classList.add('is-shown')));
    countUp(total, Number(total.dataset.totalMinutes || 0), 1100);
    await sleep(900);
    await moveTo(total);
    await sleep(3600);

    await moveTo(tabs.track);
    await click(tabs.track);
  }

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
