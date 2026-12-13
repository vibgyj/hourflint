<?php

use App\Services\AdminStatsService;
use App\Services\VisitStatsService;
use App\Util;

$days = (int) $stats['days'];
$totals = $stats['totals'];
$period = $stats['period'];
$visits = $stats['visits'];
$percent = static fn(int $part, int $whole): string => $whole > 0 ? round($part * 100 / $whole) . '%' : '–';
$hours = static fn(int $seconds): string => number_format($seconds / 3600, $seconds < 36000 ? 1 : 0) . 'h';

$tiles = [
    ['Total users', number_format($totals['users']), number_format($period['signups']) . ' new in ' . $days . ' days'],
    ['Active users', number_format($period['active']), 'tracked time in ' . $days . ' days'],
    ['Hours tracked', $hours($period['seconds']), $hours($totals['seconds']) . ' all time'],
    ['Visits', number_format($visits['visits']), number_format($visits['views']) . ' page views'],
    ['New users who tracked time', $percent($period['activated'], $period['signups']), $period['activated'] . ' of ' . $period['signups'] . ' signups'],
    ['Timers running', number_format($totals['running']), 'right now'],
];
$breakdowns = ['device' => 'Device', 'platform' => 'Platform', 'browser' => 'Browser', 'country' => 'Country', 'page' => 'Page views'];
$maxRows = 10;
?>
<div class="page-head">
  <h1 class="page-title">Admin</h1>
  <p class="page-sub">Totals across all accounts. Days and weeks are in UTC. <a href="<?= Util::e($url('/admin/users')) ?>" data-users-open>See all users</a></p>
</div>

<dialog class="popup" data-users-dialog aria-labelledby="users-title">
  <div class="card-head">
    <h3 id="users-title">Users</h3>
    <form method="dialog"><button type="submit" class="btn-ghost btn-small">Close</button></form>
  </div>
  <div data-users-body aria-live="polite"></div>
</dialog>

<nav class="segmented admin-range" aria-label="Period">
  <?php foreach (AdminStatsService::RANGES as $range): ?>
    <a href="<?= Util::e($url('/admin')) ?>?days=<?= $range ?>"<?= $range === $days ? ' class="active" aria-current="true"' : '' ?>><?= $range ?> days</a>
  <?php endforeach; ?>
</nav>

<section class="admin-tiles" aria-label="Summary">
  <?php foreach ($tiles as [$label, $value, $note]): ?>
    <div class="card admin-tile">
      <span class="field-label"><?= Util::e($label) ?></span>
      <strong><?= Util::e($value) ?></strong>
      <span class="muted"><?= Util::e($note) ?></span>
    </div>
  <?php endforeach; ?>
</section>

<section class="card">
  <h3>By week</h3>
  <div class="table-wrap">
    <table class="admin-table">
      <thead><tr><th>Week of</th><th>Visits</th><th>Signups</th><th>Active users</th><th>Hours tracked</th></tr></thead>
      <tbody>
        <?php foreach ($stats['weeks'] as $i => $week): ?>
          <tr>
            <td><?= Util::e(gmdate('j M Y', $week['start_utc'])) ?><?= $i === 0 ? ' <span class="muted">(so far)</span>' : '' ?></td>
            <td><?= number_format($week['visits']) ?></td>
            <td><?= number_format($week['signups']) ?></td>
            <td><?= number_format($week['active']) ?></td>
            <td><?= Util::e($hours($week['seconds'])) ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</section>

<div class="report-grid">
  <?php foreach ($breakdowns as $metric => $title): $rows = $visits['breakdowns'][$metric]; $sum = array_sum(array_column($rows, 'total')); ?>
    <section class="card">
      <h3><?= Util::e($title) ?></h3>
      <?php if ($rows === []): ?>
        <p class="muted">No visits counted in this period.</p>
      <?php else: ?>
        <div class="time-tree">
          <?php foreach (array_slice($rows, 0, $maxRows) as $row): ?>
            <div class="tree-row">
              <span class="tree-label" title="<?= Util::e($row['value']) ?>"><?= Util::e($metric === 'country' ? Util::countryName($row['value']) : $row['value']) ?></span>
              <span class="tree-bar" aria-hidden="true"><span style="width: <?= round($row['total'] * 100 / $sum, 1) ?>%"></span></span>
              <span class="tree-pct"><?= $percent($row['total'], $sum) ?></span>
              <span class="tree-dur"><?= number_format($row['total']) ?></span>
            </div>
          <?php endforeach; ?>
        </div>
        <?php if (count($rows) > $maxRows): ?>
          <p class="muted">and <?= count($rows) - $maxRows ?> more</p>
        <?php endif; ?>
        <?php if ($metric === 'country' && count($rows) === 1 && $rows[0]['value'] === VisitStatsService::UNKNOWN): ?>
          <p class="muted">Countries need Cloudflare, or a GeoIP module on the web server.</p>
        <?php endif; ?>
      <?php endif; ?>
    </section>
  <?php endforeach; ?>
</div>

<p class="muted admin-note">
  <?php if (!$visits_enabled): ?><strong>Visit counting is turned off</strong> (<code>stats.visits</code>). <?php endif; ?>
  Visits cover signed-out visitors to the public pages, at most one per browser session per day, without known bots.
  An active user has a time entry that started in the period. Deleted accounts drop out of every number except visits.
</p>
