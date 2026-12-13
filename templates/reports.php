<?php

use App\Services\ReportService;
use App\Util;

require_once __DIR__ . '/partials/activity_map.php';
require_once __DIR__ . '/partials/time_tree.php';

$timezone = (string) $user['timezone'];
$overall = $report['overall'];
$selectedCategoryId = (int) ($report['category_id'] ?? 0);
$selectedTaskId = (int) ($report['task_id'] ?? 0);
$activityUrl = static fn(string $period): string => $url('/reports?' . http_build_query(array_filter([
    'range' => $report['range'],
    'aggregate' => $report['aggregate'],
    'start' => $report['start_defaulted'] ? null : $report['start_input'],
    'category_id' => $selectedCategoryId,
    'task_id' => $selectedTaskId,
    'activity' => $period,
])));
$bucketFormat = $report['aggregate'] === '24h' ? 'D d M, h:i A' : 'D d M';
?>

<?php // Works as a plain GET form; with JavaScript, reports.js loads /api/v1/reports and redraws in place. ?>
<div class="reports" data-reports
  data-api="<?= Util::e($url("/api/v1")) ?>"
  data-timezone="<?= Util::e($timezone) ?>">

<div class="page-head">
  <h1 class="page-title">Reports</h1>
  <p class="page-sub">Where your time went, by category and task.</p>
</div>

<div class="dashboard-flash" data-reports-flash role="status" aria-live="polite"></div>

<section class="card">
  <form method="get" action="<?= Util::e($url('/reports')) ?>" class="report-filters" data-report-filters>
    <input type="hidden" name="activity" value="<?= Util::e($activity['period']) ?>" data-activity-input>
    <fieldset class="filter-group">
      <legend>Range</legend>
      <div class="segmented">
        <?php foreach (array_keys(ReportService::RANGES) as $key): $label = $key; ?>
          <label><input type="radio" name="range" value="<?= Util::e($key) ?>" <?= $report['range'] === $key ? 'checked' : '' ?> data-autosubmit data-range-input><span><?= Util::e($label) ?></span></label>
        <?php endforeach; ?>
      </div>
    </fieldset>

    <fieldset class="filter-group">
      <legend>Aggregate by</legend>
      <div class="segmented">
        <?php foreach (array_keys(ReportService::RANGES) as $key): $label = $key; ?>
          <?php $tooBig = ReportService::rangeSeconds($key) > ReportService::rangeSeconds($report['range']); ?>
          <label class="<?= $tooBig ? 'disabled' : '' ?>" data-aggregate-option><input type="radio" name="aggregate" value="<?= Util::e($key) ?>" <?= $report['aggregate'] === $key ? 'checked' : '' ?> <?= $tooBig ? 'disabled' : '' ?> data-autosubmit><span><?= Util::e($label) ?></span></label>
        <?php endforeach; ?>
      </div>
    </fieldset>

    <div class="filter-group">
      <label class="filter-label" for="report-start">Starting from</label>
      <span class="row start-row">
        <input id="report-start" type="datetime-local" name="start" value="<?= Util::e((string) $report['start_input']) ?>" <?= $report['start_defaulted'] ? 'data-default-start' : '' ?>>
        <button type="submit">Apply</button>
      </span>
    </div>

    <label class="filter-group">
      <span class="filter-label">Category</span>
      <select name="category_id" data-autosubmit data-report-category>
        <option value="">All categories</option>
        <?php foreach ($category_options as $category): ?>
          <option value="<?= (int) $category['id'] ?>" <?= $selectedCategoryId === (int) $category['id'] ? 'selected' : '' ?>><?= Util::e((string) $category['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </label>

    <label class="filter-group">
      <span class="filter-label">Task</span>
      <?php // Every task is listed; reports.js narrows the list to the chosen category. ?>
      <select name="task_id" data-autosubmit data-report-task>
        <option value="">All tasks</option>
        <?php foreach ($category_options as $category): ?>
          <?php $categoryTasks = array_filter($task_options, static fn(array $task): bool => (int) $task['category_id'] === (int) $category['id']); ?>
          <?php if ($categoryTasks): ?>
            <optgroup label="<?= Util::e((string) $category['name']) ?>" data-category-id="<?= (int) $category['id'] ?>">
              <?php foreach ($categoryTasks as $task): ?>
                <option value="<?= (int) $task['id'] ?>" <?= $selectedTaskId === (int) $task['id'] ? 'selected' : '' ?>><?= Util::e((string) $task['name']) ?></option>
              <?php endforeach; ?>
            </optgroup>
          <?php endif; ?>
        <?php endforeach; ?>
      </select>
    </label>
  </form>
  <p class="muted report-window" data-report-window>
    <?= Util::e($report['start_local']->format('D d M Y, h:i A')) ?> → <?= Util::e($report['end_local']->format('D d M Y, h:i A')) ?> (<?= Util::e($timezone) ?>)
  </p>
</section>

<?php // Follows the category and task filters above, but has its own period. ?>
<section class="activity" data-activity aria-label="Activity">
  <?php hourflintRenderActivityMap($activity, $activityUrl); ?>
</section>

<div class="report-grid">
  <section class="card">
    <div class="card-head">
      <h3>Whole range</h3>
      <span class="tree-total" data-report-total><strong><?= Util::e(Util::formatHours((int) $overall['total_seconds'])) ?></strong></span>
    </div>
    <div data-report-overall>
    <?php hourflintRenderTimeTree($overall, [
      'timezone' => $timezone,
      'with_items' => true,
      'empty_text' => 'No tracked time in this range.',
    ]); ?>
    </div>
  </section>

  <section class="card">
    <div class="card-head">
      <h3 data-report-per>Per <?= Util::e($report['aggregate']) ?></h3>
      <span class="muted" data-report-periods><?= count($report['buckets']) ?> <?= count($report['buckets']) === 1 ? 'period' : 'periods' ?></span>
    </div>
    <div data-report-buckets>
    <?php if ((int) $overall['total_seconds'] === 0): ?>
      <p class="muted tree-empty">No tracked time in this range.</p>
    <?php else: ?>
      <div class="bucket-list">
        <?php foreach ($report['buckets'] as $bucket): ?>
          <?php
            $bucketLabel = $bucket['start_local']->format($bucketFormat);
            if ($report['aggregate'] !== '24h') {
                $bucketLabel .= ' – ' . $bucket['end_local']->modify('-1 second')->format($bucketFormat);
            }
            $bucketSeconds = (int) $bucket['total_seconds'];
            $bucketPct = round($bucketSeconds / max(1, (int) $overall['total_seconds']) * 100, 1);
          ?>
          <?php if ($bucketSeconds === 0): ?>
            <div class="bucket bucket-empty">
              <div class="tree-row"><span class="tree-label"><?= Util::e($bucketLabel) ?></span><span class="tree-dur muted">—</span></div>
            </div>
          <?php else: ?>
            <details class="bucket" open>
              <summary>
                <span class="tree-label"><?= Util::e($bucketLabel) ?></span>
                <span class="tree-bar" aria-hidden="true"><span style="width:<?= $bucketPct ?>%"></span></span>
                <span class="tree-pct"><?= $bucketPct ?>%</span>
                <span class="tree-dur"><?= Util::e(Util::formatHours($bucketSeconds)) ?></span>
              </summary>
              <?php hourflintRenderTimeTree($bucket, ['timezone' => $timezone, 'with_items' => false]); ?>
            </details>
          <?php endif; ?>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
    </div>
  </section>
</div>

</div>
<script src="<?= Util::e($asset('/assets/hourflint.js')) ?>" defer></script>
<script src="<?= Util::e($asset('/assets/reports.js')) ?>" defer></script>
