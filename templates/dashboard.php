<?php use App\Util; ?>

<?php
$composerCategories = $composer['categories'] ?? [];
$composerTasks = $composer['tasks'] ?? [];
$serverNowUtc = (int) ($server_now_utc ?? time());
$runningStartedAtUtc = $running ? (int) ($running['started_at_utc'] ?? 0) : 0;
$historyRange = (string) ($history['range'] ?? \App\Services\ReportService::DEFAULT_HISTORY_RANGE);
$historyTotal = (int) ($history['total_seconds'] ?? 0);
?>

<?php
// The page works with plain form posts. With JavaScript, dashboard.js sends
// the same actions to /api/v1 and updates the page in place instead.
?>
<div class="dashboard" data-dashboard
  data-api="<?= Util::e($url('/api/v1')) ?>"
  data-timezone="<?= Util::e((string) $user['timezone']) ?>"
  data-range="<?= Util::e($historyRange) ?>"
  data-server-now="<?= $serverNowUtc ?>"
  data-auto-stop-after="<?= (int) ($auto_stop_minutes ?? 0) * 60 ?>">

<div class="page-head">
  <h1 class="page-title">Hello, <?= Util::e((string) $user['name']) ?></h1>
  <p class="page-sub" data-timer-status><?= $running ? 'A timer is running.' : 'What are you working on?' ?></p>
</div>

<div class="dashboard-flash" data-dashboard-flash role="status" aria-live="polite"></div>

<section class="card timer-card">

  <?php // Both timer states are always rendered; the inactive one is hidden. ?>
  <form method="post" action="<?= Util::e($url('/timer/stop')) ?>" class="timer-composer timer-running" data-timer-running data-running-task-id="<?= (int) ($running['task_id'] ?? 0) ?>" data-running-since="<?= $runningStartedAtUtc ?>" data-elapsed-baseline="<?= $running ? max(0, $serverNowUtc - $runningStartedAtUtc) : 0 ?>"<?= $running ? '' : ' hidden' ?>>
    <input type="hidden" name="_csrf" value="<?= Util::e($csrf_token) ?>">
    <div class="timer-row timer-row-running">
      <label class="sr-only" for="running-category-input">Category</label>
      <input id="running-category-input" value="<?= Util::e((string) ($running['category_name'] ?? '')) ?>" disabled aria-label="Running category <?= Util::e((string) ($running['category_name'] ?? '')) ?>" data-running-category>
      <label class="sr-only" for="running-task-input">Task</label>
      <input id="running-task-input" value="<?= Util::e((string) ($running['task_name'] ?? '')) ?>" disabled aria-label="Running task <?= Util::e((string) ($running['task_name'] ?? '')) ?>" data-running-task>
      <button type="submit" class="btn-stop">Stop</button>
      <span class="timer-elapsed-inline"><span class="muted">Running</span> <strong data-elapsed>00:00:00</strong></span>
    </div>
  </form>

  <form method="post" action="<?= Util::e($url('/timer/start')) ?>" class="timer-composer" data-timer-composer<?= $running ? ' hidden' : '' ?>>
    <input type="hidden" name="_csrf" value="<?= Util::e($csrf_token) ?>">
    <input type="hidden" name="category_id" value="" data-selected-category-id>
    <input type="hidden" name="task_id" value="" data-selected-task-id>

    <div class="timer-row">
      <label class="sr-only" for="timer-category-input">Category</label>
      <div class="combobox" data-combobox="category">
        <input id="timer-category-input" name="category_name" placeholder="Category" autocomplete="off" required role="combobox" aria-autocomplete="list" aria-haspopup="listbox" aria-expanded="false" aria-controls="timer-category-listbox" aria-activedescendant="" data-combobox-input="category">
        <ul id="timer-category-listbox" role="listbox" class="combobox-list" hidden data-combobox-list="category"></ul>
      </div>

      <label class="sr-only" for="timer-task-input">Task</label>
      <div class="combobox" data-combobox="task">
        <input id="timer-task-input" name="task_name" placeholder="Task" autocomplete="off" required role="combobox" aria-autocomplete="list" aria-haspopup="listbox" aria-expanded="false" aria-controls="timer-task-listbox" aria-activedescendant="" data-combobox-input="task">
        <ul id="timer-task-listbox" role="listbox" class="combobox-list" hidden data-combobox-list="task"></ul>
      </div>

      <button type="submit">Start</button>
    </div>
  </form>

  <script type="application/json" data-timer-composer-source><?= json_encode(['categories' => $composerCategories, 'tasks' => $composerTasks], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
</section>

<?php if (!empty($news_offer)): ?>
  <section class="card news-prompt" aria-label="News by email">
    <div class="news-choice">
      <span><?= Util::e($news_offer['label']) ?> <small><?= Util::e($news_offer['hint']) ?></small></span>
    </div>
    <form method="post" action="<?= Util::e($url('/settings/news')) ?>" class="row">
      <input type="hidden" name="_csrf" value="<?= Util::e($csrf_token) ?>">
      <input type="hidden" name="from" value="dashboard">
      <input type="hidden" name="news_offer" value="<?= Util::e($news_offer['id']) ?>">
      <button type="submit" name="news" value="" class="btn-ghost btn-small">No thanks</button>
      <button type="submit" name="news" value="1" class="btn-small">Yes, email me</button>
    </form>
  </section>
<?php endif; ?>

<?php require_once __DIR__ . '/partials/activity_map.php'; ?>
<section class="activity" data-activity data-period="<?= Util::e($activity['period']) ?>" aria-label="Activity">
  <?php hourflintRenderActivityMap($activity, static fn(string $period): string => $url('/?activity=' . $period)); ?>
</section>

<?php require_once __DIR__ . '/partials/time_tree.php'; ?>
<section class="card history-card" data-history>
  <div class="card-head">
    <h3>History</h3>
    <nav class="segmented" aria-label="History range">
      <?php foreach (array_keys(\App\Services\ReportService::RANGES) as $rangeKey): ?>
        <a href="<?= Util::e($url(\App\ViewState::historyPath($rangeKey))) ?>" data-history-range="<?= Util::e($rangeKey) ?>" class="<?= $historyRange === $rangeKey ? 'active' : '' ?>"<?= $historyRange === $rangeKey ? ' aria-current="page"' : '' ?>><?= Util::e($rangeKey) ?></a>
      <?php endforeach; ?>
    </nav>
  </div>
  <p class="tree-total" data-history-total>Last <?= Util::e($historyRange) ?> · <strong><?= Util::e(Util::formatHours($historyTotal)) ?></strong> tracked</p>
  <div data-history-tree>
  <?php hourflintRenderTimeTree($history ?? [], [
    'timezone' => (string) $user['timezone'],
    'with_items' => true,
    'editable' => true,
    'url' => $url,
    'csrf' => $csrf_token,
    'return_range' => $historyRange,
    'resume' => true,
    'running_task_id' => $running ? (int) ($running['task_id'] ?? 0) : 0,
    'empty_text' => 'No completed entries in the last ' . $historyRange . '.',
  ]); ?>
  </div>
</section>

<section class="card">
  <h3>Add manual entry</h3>
  <form method="post" action="<?= Util::e($url('/entries/create')) ?>" class="manual-entry-row" data-manual-entry>
    <input type="hidden" name="_csrf" value="<?= Util::e($csrf_token) ?>">
    <input type="hidden" name="range" value="<?= Util::e($historyRange) ?>">
    <label class="sr-only" for="manual-task">Task</label>
    <select id="manual-task" name="task_id" required data-manual-task>
      <option value="">Task…</option>
      <?php foreach ($categories as $category): ?>
        <?php foreach ($category['tasks'] as $task): ?>
          <option value="<?= (int) $task['id'] ?>"><?= Util::e((string) $category['name']) ?> / <?= Util::e((string) $task['name']) ?></option>
        <?php endforeach; ?>
      <?php endforeach; ?>
    </select>
    <label class="sr-only" for="manual-start">Start date and time</label>
    <input id="manual-start" type="datetime-local" name="started_at" required>
    <label class="sr-only" for="manual-end">End date and time</label>
    <input id="manual-end" type="datetime-local" name="ended_at" required>
    <button type="submit">Add entry</button>
  </form>
</section>

</div>
<script src="<?= Util::e($asset('/assets/hourflint.js')) ?>" defer></script>
<script src="<?= Util::e($asset('/assets/dashboard.js')) ?>" defer></script>
