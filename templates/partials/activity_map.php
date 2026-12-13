<?php

declare(strict_types=1);

use App\Services\ReportService;
use App\Util;

if (!function_exists('hourflintRenderActivityMap')) {
    /**
     * Renders a year of days as a grid, one column per week (Sunday first),
     * stronger color for more tracked time, with small links to switch the period.
     * public/assets/hourflint.js (activityHtml) produces the same markup in the
     * browser; change both together.
     *
     * @param array $activity from ReportService::activity()
     * @param callable(string): string $periodUrl link for a period
     */
    function hourflintRenderActivityMap(array $activity, callable $periodUrl): void
    {
        $days = $activity['days'];
        $offset = (int) (new DateTimeImmutable($days[0]['date']))->format('w');
        $weeks = intdiv($offset + count($days) + 6, 7);
        $label = static fn(string $period): string => $period === ReportService::DEFAULT_ACTIVITY_PERIOD ? 'last 12m' : $period;
        $summary = Util::formatHours($activity['total_seconds']) . ' tracked on ' . $activity['active_days'] . ' ' . ($activity['active_days'] === 1 ? 'day' : 'days');
        ?>
        <div class="activity-grid" style="--weeks:<?= $weeks ?>" role="img" aria-label="Activity by day, <?= Util::e($label($activity['period'])) ?>: <?= Util::e($summary) ?>">
          <?php
            foreach ($days as $i => $day) {
                $week = intdiv($offset + $i, 7) + 1;
                // Named where the month starts, unless the name would not fit.
                if (str_ends_with($day['date'], '-01') && $week <= $weeks - 2) {
                    echo '<span class="activity-month" style="grid-column:' . $week . ' / span 3">' . (new DateTimeImmutable($day['date']))->format('M') . '</span>';
                }
            }
            foreach ($days as $i => $day) {
                $cell = $offset + $i;
                $text = (new DateTimeImmutable($day['date']))->format('D d M Y') . ': ' . ($day['seconds'] > 0 ? Util::formatHours($day['seconds']) : 'nothing tracked');
                echo '<i class="activity-day" data-level="' . $day['level'] . '" style="grid-area:' . ($cell % 7 + 2) . ' / ' . (intdiv($cell, 7) + 1) . '" title="' . Util::e($text) . '"></i>';
            }
          ?>
        </div>
        <div class="activity-foot">
          <span><?= Util::e($summary) ?></span>
          <nav class="activity-periods" aria-label="Activity period">
            <?php foreach ($activity['periods'] as $period): ?>
              <a href="<?= Util::e($periodUrl($period)) ?>" data-activity-period="<?= Util::e($period) ?>"<?= $period === $activity['period'] ? ' aria-current="true"' : '' ?>><?= Util::e($label($period)) ?></a>
            <?php endforeach; ?>
          </nav>
        </div>
        <?php
    }
}
