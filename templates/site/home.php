<?php

use App\Util;

// Sample data for the animated demo. It mirrors the real dashboard (history
// tree, last 7 days) and reports page (whole range + per-24h buckets).
$demoHistory = [
    'Admin' => [['key' => 'email', 'name' => 'Email', 'entries' => 3, 'minutes' => 105]],
    'Client work' => [['key' => 'landing', 'name' => 'Landing page', 'entries' => 5, 'minutes' => 690]],
    'Product' => [['key' => 'review', 'name' => 'Code review', 'entries' => 3, 'minutes' => 390]],
];
$demoBuckets = [
    'Mon 23 Nov, 12:00 AM' => ['Client work' => 150, 'Product' => 120],
    'Tue 24 Nov, 12:00 AM' => ['Admin' => 30, 'Client work' => 240],
    'Wed 25 Nov, 12:00 AM' => ['Product' => 90],
];
$demoTotal = 0;
foreach ($demoHistory as $tasks) {
    foreach ($tasks as $task) {
        $demoTotal += $task['minutes'];
    }
}
$hm = static fn(int $minutes): string => sprintf('%dh %02dm', intdiv($minutes, 60), $minutes % 60);
$pct = static fn(int $part, int $whole): string => (string) round($whole > 0 ? $part / $whole * 100 : 0, 1);

/** One tree row, in the same column order as the app: label, bar, %, duration, action. */
$demoRow = static function (string $kind, string $label, int $minutes, int $whole, string $extra = '', string $action = '') use ($hm, $pct): string {
    $p = $pct($minutes, $whole);
    return '<div class="d-row d-row-' . $kind . '">'
        . '<span class="d-label"><i class="d-chev' . ($kind === 'cat' ? ' is-open' : '') . '"></i>' . Util::e($label) . $extra . '</span>'
        . '<span class="d-bar"><span style="width:' . $p . '%"></span></span>'
        . '<span class="d-pct">' . $p . '%</span>'
        . '<span class="d-dur">' . Util::e($hm($minutes)) . '</span>'
        . ($action !== '' ? '<span class="d-act">' . $action . '</span>' : '')
        . '</div>';
};
$resumePill = '<span class="d-resume" data-demo-resume><svg viewBox="0 0 16 16"><path d="M5 3.5v9l7-4.5z" fill="currentColor"/></svg>Resume</span>';
?>
<section class="hero">
  <div class="site-wrap hero-inner">
    <div class="hero-copy">
      <p class="eyebrow">Free &amp; open source</p>
      <h1>Track your time without the busywork.</h1>
      <p class="hero-lead">Type what you're working on and press start. Stop, resume and fix entries in a click, then see exactly where your hours went.</p>
      <div class="hero-ctas">
        <a class="site-btn site-btn-primary site-btn-lg" href="<?= Util::e($url('/auth/register')) ?>">Start tracking free</a>
        <a class="site-btn site-btn-ghost site-btn-lg" href="https://github.com/vibgyj/hourflint" rel="noopener">View on GitHub</a>
      </div>
      <p class="hero-note">No credit card. No setup. MIT licensed, so you can host it yourself.</p>
    </div>

    <div class="hero-demo">
      <div class="demo" data-demo role="img" aria-label="Animated demo of the Hourflint dashboard: typing a category and task, starting the timer, stopping it, resuming an earlier task, then opening the reports page.">
        <div class="demo-chrome" aria-hidden="true">
          <span class="demo-dot"></span><span class="demo-dot"></span><span class="demo-dot"></span>
          <span class="demo-url">hourflint.com</span>
        </div>
        <div class="demo-app" aria-hidden="true">
          <div class="d-topbar">
            <span class="d-brand"><span class="d-brand-mark"></span>Hourflint</span>
            <span class="d-nav">
              <span class="d-nav-link is-active" data-demo-tab="track">Dashboard</span>
              <span class="d-nav-link" data-demo-tab="reports">Reports</span>
              <span class="d-nav-link">Settings</span>
              <span class="d-logout">Log out</span>
            </span>
          </div>

          <div class="demo-view" data-demo-view="track">
            <div class="d-page-head">
              <strong>Hello, Alex</strong>
              <small data-demo-sub>What are you working on?</small>
            </div>

            <div class="d-card">
              <div class="d-composer" data-demo-composer>
                <div class="d-input" data-demo-field="category">
                  <span class="d-placeholder">Category</span><span class="d-value"></span>
                  <ul class="d-suggest" data-demo-suggest hidden></ul>
                </div>
                <div class="d-input" data-demo-field="task">
                  <span class="d-placeholder">Task</span><span class="d-value"></span>
                  <ul class="d-suggest" data-demo-suggest hidden></ul>
                </div>
                <span class="d-btn" data-demo-start>Start</span>
                <span class="d-btn d-btn-stop" data-demo-stop>Stop</span>
                <span class="d-elapsed"><span class="d-running-label">Running</span><strong data-demo-clock>00:00:00</strong></span>
              </div>
            </div>

            <div class="d-card">
              <div class="d-card-head">
                <strong>History</strong>
                <span class="d-seg"><span>24h</span><span class="is-active">7d</span><span>30d</span></span>
              </div>
              <p class="d-total">Last 7d · <strong><?= Util::e($hm($demoTotal)) ?></strong> tracked</p>
              <div class="d-tree" data-demo-history>
                <?php foreach ($demoHistory as $category => $tasks): ?>
                  <?php $categoryMinutes = array_sum(array_column($tasks, 'minutes')); ?>
                  <div class="d-cat" data-demo-cat="<?= Util::e($category) ?>">
                    <?= $demoRow('cat', $category, $categoryMinutes, $demoTotal) ?>
                    <div class="d-children">
                      <?php foreach ($tasks as $task): ?>
                        <div data-demo-task="<?= Util::e($task['key']) ?>" data-entries="<?= (int) $task['entries'] ?>">
                          <?= $demoRow('task', $task['name'], $task['minutes'], $demoTotal, ' <small class="d-count">' . (int) $task['entries'] . ' entries</small>', $resumePill) ?>
                        </div>
                      <?php endforeach; ?>
                    </div>
                  </div>
                <?php endforeach; ?>
              </div>
            </div>
          </div>

          <div class="demo-view" data-demo-view="reports" hidden>
            <div class="d-page-head">
              <strong>Reports</strong>
              <small>Where your time went, by category and task.</small>
            </div>
            <div class="d-card d-filters">
              <span class="d-filter"><small>Range</small><span class="d-seg"><span>24h</span><span class="is-active">7d</span><span>30d</span></span></span>
              <span class="d-filter"><small>Aggregate by</small><span class="d-seg"><span class="is-active">24h</span><span>7d</span><span class="is-disabled">30d</span></span></span>
            </div>
            <div class="d-report-grid">
              <div class="d-card">
                <div class="d-card-head"><strong>Whole range</strong><strong><?= Util::e($hm($demoTotal)) ?></strong></div>
                <div class="d-tree d-tree-compact">
                  <?php foreach ($demoHistory as $category => $tasks): ?>
                    <?php $categoryMinutes = array_sum(array_column($tasks, 'minutes')); ?>
                    <div class="d-cat" data-demo-report-cat="<?= Util::e($category) ?>">
                      <?= $demoRow('cat', $category, $categoryMinutes, $demoTotal) ?>
                      <div class="d-children">
                        <?php foreach ($tasks as $task): ?>
                          <?= $demoRow('task', $task['name'], $task['minutes'], $demoTotal) ?>
                        <?php endforeach; ?>
                      </div>
                    </div>
                  <?php endforeach; ?>
                </div>
              </div>
              <div class="d-card">
                <div class="d-card-head"><strong>Per 24h</strong><small>7 periods</small></div>
                <?php foreach ($demoBuckets as $label => $categories): $bucketTotal = array_sum($categories); ?>
                  <div class="d-bucket">
                    <div class="d-bucket-head"><span class="d-label"><i class="d-chev is-open"></i><?= Util::e($label) ?></span><span class="d-dur"><?= Util::e($hm($bucketTotal)) ?></span></div>
                    <div class="d-tree d-tree-compact">
                      <?php foreach ($categories as $category => $minutes): ?>
                        <?= $demoRow('cat', $category, $minutes, $bucketTotal) ?>
                      <?php endforeach; ?>
                    </div>
                  </div>
                <?php endforeach; ?>
              </div>
            </div>
          </div>
        </div>
        <span class="demo-cursor" data-demo-cursor aria-hidden="true"></span>
      </div>

      <ol class="demo-steps" data-demo-steps>
        <li class="is-active">Create a task</li>
        <li>Start</li>
        <li>Stop</li>
        <li>Resume</li>
        <li>Check reports</li>
      </ol>
    </div>
  </div>
</section>

<section class="section" id="features">
  <div class="site-wrap">
    <div class="section-head">
      <h2>Everything you need, nothing you don't</h2>
      <p>Hourflint does one job well: an honest record of where your time goes.</p>
    </div>
    <div class="feature-grid">
      <article class="feature">
        <span class="feature-icon" aria-hidden="true">▶</span>
        <h3>One-click timers</h3>
        <p>Start, stop and resume from one place. Starting a new task stops the previous one, so you never have two clocks running.</p>
      </article>
      <article class="feature">
        <span class="feature-icon" aria-hidden="true">✎</span>
        <h3>Organised as you type</h3>
        <p>Type a category and a task. If they don't exist yet, Hourflint creates them as the timer starts. No setup first.</p>
      </article>
      <article class="feature">
        <span class="feature-icon" aria-hidden="true">▤</span>
        <h3>Clear reports</h3>
        <p>Totals by category and task for any day, week or month, split into daily or weekly buckets, in your own timezone.</p>
      </article>
      <article class="feature">
        <span class="feature-icon" aria-hidden="true">↺</span>
        <h3>Easy corrections</h3>
        <p>Forgot to start the timer? Add or edit entries afterwards. Your history stays accurate without the guilt.</p>
      </article>
      <article class="feature">
        <span class="feature-icon" aria-hidden="true">✉</span>
        <h3>No passwords</h3>
        <p>Sign in with a one-time code sent to your email. Nothing to remember, nothing to leak.</p>
      </article>
      <article class="feature">
        <span class="feature-icon" aria-hidden="true">{ }</span>
        <h3>Open source, with an API</h3>
        <p>MIT licensed PHP and SQLite. Host it on cheap shared hosting, automate it through the JSON API, or let Claude and other AI assistants track time over MCP.</p>
      </article>
    </div>
  </div>
</section>

<section class="section section-alt" id="how-it-works">
  <div class="site-wrap">
    <div class="section-head">
      <h2>How it works</h2>
      <p>Three steps, and the third one is optional.</p>
    </div>
    <ol class="how-steps">
      <li>
        <span class="how-num">1</span>
        <h3>Type and start</h3>
        <p>Write what you're doing, like "Client work → Landing page", and press <strong>Start</strong>.</p>
      </li>
      <li>
        <span class="how-num">2</span>
        <h3>Stop or switch</h3>
        <p>Press <strong>Stop</strong> when you're done, or resume a recent task. The running timer moves over automatically.</p>
      </li>
      <li>
        <span class="how-num">3</span>
        <h3>Review your week</h3>
        <p>Open <strong>Reports</strong> to see your hours by category and day, and spot where the time really goes.</p>
      </li>
    </ol>
  </div>
</section>

<section class="section" id="self-host">
  <div class="site-wrap split">
    <div>
      <h2>Your data, your server, if you want</h2>
      <p>Use the free hosted version, or run the same open-source code yourself. Hourflint is plain PHP 8.2 with a single SQLite file: no Docker, no build step, no database server. It even runs on inexpensive shared hosting.</p>
      <p><a class="site-link-arrow" href="<?= Util::e($url('/blog/self-host-time-tracker-shared-hosting')) ?>">Read the self-hosting guide</a></p>
    </div>
    <pre class="code-card" aria-label="Example API calls"><code><span class="code-comment"># Start a timer from a script</span>
curl -X POST <?= Util::e($absolute_url('/api/v1/timer/start')) ?> \
  -H "Authorization: Bearer $HOURFLINT_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"category_name":"Client work","task_name":"Landing page"}'

<span class="code-comment"># ...and stop it</span>
curl -X POST <?= Util::e($absolute_url('/api/v1/timer/stop')) ?> \
  -H "Authorization: Bearer $HOURFLINT_TOKEN"</code></pre>
  </div>
</section>

<?php if (!empty($posts)): ?>
  <section class="section section-alt">
    <div class="site-wrap">
      <div class="section-head section-head-row">
        <h2>From the blog</h2>
        <a class="site-link-arrow" href="<?= Util::e($url('/blog')) ?>">All posts</a>
      </div>
      <div class="post-grid">
        <?php foreach ($posts as $post): ?>
          <?php require __DIR__ . '/post_card.php'; ?>
        <?php endforeach; ?>
      </div>
    </div>
  </section>
<?php endif; ?>

<?php if (!empty($faq)): ?>
  <section class="section<?= empty($posts) ? ' section-alt' : '' ?>" id="faq">
    <div class="site-wrap">
      <div class="section-head">
        <h2>Frequently asked questions</h2>
      </div>
      <div class="faq-list">
        <?php foreach ($faq as $item): ?>
          <details class="faq-item">
            <summary><?= Util::e($item['q']) ?></summary>
            <p><?= Util::e($item['a']) ?></p>
          </details>
        <?php endforeach; ?>
      </div>
    </div>
  </section>
<?php endif; ?>

<section class="section cta-band">
  <div class="site-wrap cta-inner">
    <h2>Find out where your week went.</h2>
    <p>Start your first timer in about ten seconds.</p>
    <a class="site-btn site-btn-light site-btn-lg" href="<?= Util::e($url('/auth/register')) ?>">Create a free account</a>
  </div>
</section>
