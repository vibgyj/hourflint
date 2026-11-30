<?php

use App\Util;

// Sample week for the animated demo's report view (hours per day).
$demoWeek = [
    'Client work' => ['color' => 'a', 'hours' => [3.5, 4, 2.5, 5, 3, 0, 0]],
    'Product' => ['color' => 'b', 'hours' => [2, 1.5, 3, 1, 2.5, 0.5, 0]],
    'Admin' => ['color' => 'c', 'hours' => [1, 0.5, 1, 0.75, 0.5, 0, 0]],
];
$demoDays = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
$demoMaxHours = 8;
$demoTotal = array_sum(array_map(static fn(array $c): float => array_sum($c['hours']), $demoWeek));
$hm = static fn(float $hours): string => sprintf('%dh %02dm', (int) floor($hours), (int) round(($hours - floor($hours)) * 60));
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
      <div class="demo" data-demo role="img" aria-label="Animated demo: typing a category and task, starting the timer, stopping it, resuming an earlier task, then opening the weekly report.">
        <div class="demo-chrome" aria-hidden="true">
          <span class="demo-dot"></span><span class="demo-dot"></span><span class="demo-dot"></span>
          <span class="demo-url">hourflint.com</span>
        </div>
        <div class="demo-app" aria-hidden="true">
          <div class="demo-nav">
            <span class="demo-brand"><span class="site-brand-mark"></span>Hourflint</span>
            <span class="demo-tab is-active" data-demo-tab="track">Dashboard</span>
            <span class="demo-tab" data-demo-tab="reports">Reports</span>
          </div>

          <div class="demo-view" data-demo-view="track">
            <div class="demo-composer">
              <div class="demo-input" data-demo-field="category"><span class="demo-placeholder">Category</span><span class="demo-value"></span></div>
              <div class="demo-input" data-demo-field="task"><span class="demo-placeholder">What are you working on?</span><span class="demo-value"></span></div>
              <span class="demo-btn" data-demo-start>Start</span>
            </div>

            <div class="demo-running" data-demo-running>
              <span class="demo-pulse"></span>
              <span class="demo-running-text"><small data-demo-run-cat>Client work</small><strong data-demo-run-task>Landing page</strong></span>
              <span class="demo-clock" data-demo-clock>00:47:12</span>
              <span class="demo-btn demo-btn-stop" data-demo-stop>Stop</span>
            </div>

            <div class="demo-history">
              <div class="demo-history-head"><span>Recent</span><span>Last 7 days</span></div>
              <ul data-demo-history>
                <li data-demo-row="code-review"><span class="demo-row-text"><small>Product</small>Code review</span><span class="demo-row-time" data-demo-row-time>1h 05m</span><span class="demo-resume" data-demo-resume title="Resume">▶</span></li>
                <li><span class="demo-row-text"><small>Admin</small>Email</span><span class="demo-row-time">0h 25m</span><span class="demo-resume">▶</span></li>
              </ul>
            </div>
          </div>

          <div class="demo-view demo-reports" data-demo-view="reports" hidden>
            <div class="demo-report-head">
              <span>This week</span>
              <strong data-demo-total data-total-minutes="<?= (int) round($demoTotal * 60) ?>"><?= Util::e($hm($demoTotal)) ?></strong>
            </div>
            <div class="demo-chart">
              <?php foreach ($demoDays as $i => $day): ?>
                <div class="demo-col">
                  <div class="demo-stack">
                    <?php foreach ($demoWeek as $category): ?>
                      <?php if ($category['hours'][$i] > 0): ?>
                        <span class="demo-seg demo-seg-<?= Util::e($category['color']) ?>" style="--h: <?= round($category['hours'][$i] / $demoMaxHours * 100, 2) ?>%; --d: <?= $i * 60 ?>ms"></span>
                      <?php endif; ?>
                    <?php endforeach; ?>
                  </div>
                  <span class="demo-day"><?= Util::e($day) ?></span>
                </div>
              <?php endforeach; ?>
            </div>
            <ul class="demo-legend">
              <?php foreach ($demoWeek as $name => $category): $sum = array_sum($category['hours']); ?>
                <li>
                  <span class="demo-swatch demo-seg-<?= Util::e($category['color']) ?>"></span>
                  <span class="demo-legend-name"><?= Util::e($name) ?></span>
                  <span class="demo-legend-bar"><span class="demo-seg-<?= Util::e($category['color']) ?>" style="--w: <?= round($sum / $demoTotal * 100, 2) ?>%"></span></span>
                  <span class="demo-legend-time"><?= Util::e($hm($sum)) ?></span>
                </li>
              <?php endforeach; ?>
            </ul>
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
        <p>MIT licensed PHP and SQLite. Host it on cheap shared hosting, or automate it through the JSON API.</p>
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

<section class="section cta-band">
  <div class="site-wrap cta-inner">
    <h2>Find out where your week went.</h2>
    <p>Start your first timer in about ten seconds.</p>
    <a class="site-btn site-btn-light site-btn-lg" href="<?= Util::e($url('/auth/register')) ?>">Create a free account</a>
  </div>
</section>
