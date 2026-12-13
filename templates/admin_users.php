<?php

use App\Util;

$timezone = (string) $user['timezone'];
$pageUrl = static fn(int $page): string => $url('/admin/users') . ($page > 1 ? '?page=' . $page : '');
$firstRow = $list['total'] === 0 ? 0 : ($list['page'] - 1) * $list['per_page'] + 1;
// Also loaded into the popup on /admin: app.js takes the [data-user-list] part.
?>
<div class="page-head">
  <p class="admin-back"><a href="<?= Util::e($url('/admin')) ?>">← Admin</a></p>
  <h1 class="page-title">Users</h1>
</div>

<section class="card" data-user-list>
  <p class="muted">Newest first. Dates are in your timezone.</p>
  <div class="table-wrap">
    <table class="admin-users">
      <thead><tr><th>Name</th><th>Email</th><th>Joined</th><th>Last tracked</th><th>News</th><th>Hours</th></tr></thead>
      <tbody>
        <?php foreach ($list['users'] as $row): ?>
          <tr>
            <td><?= Util::e($row['name']) ?></td>
            <td><?= Util::e($row['email']) ?></td>
            <td><?= Util::e(Util::utcToLocalDate($row['created_at_utc'], $timezone)) ?></td>
            <td><?= $row['last_tracked_utc'] === null ? '<span class="muted">Never</span>' : Util::e(Util::utcToLocalDate($row['last_tracked_utc'], $timezone)) ?></td>
            <td><?= $row['news'] ? 'Yes' : '<span class="muted">No</span>' ?></td>
            <td><?= Util::e(Util::formatHours($row['seconds'])) ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>

  <div class="grid-footer">
    <span class="muted"><?= $firstRow ?>–<?= $firstRow === 0 ? 0 : $firstRow + count($list['users']) - 1 ?> of <?= $list['total'] ?></span>
    <?php if ($list['pages'] > 1): ?>
      <nav class="pager" aria-label="Pagination">
        <?php if ($list['page'] > 1): ?>
          <a href="<?= Util::e($pageUrl($list['page'] - 1)) ?>" aria-label="Previous page">‹</a>
        <?php else: ?>
          <span class="disabled" aria-hidden="true">‹</span>
        <?php endif; ?>
        <span class="pager-current">Page <?= $list['page'] ?> of <?= $list['pages'] ?></span>
        <?php if ($list['page'] < $list['pages']): ?>
          <a href="<?= Util::e($pageUrl($list['page'] + 1)) ?>" aria-label="Next page">›</a>
        <?php else: ?>
          <span class="disabled" aria-hidden="true">›</span>
        <?php endif; ?>
      </nav>
    <?php endif; ?>
  </div>

  <p class="muted admin-note">
    <?php if ($subscriber_count > 0): ?>
      <a href="<?= Util::e($url('/admin/news.csv')) ?>">Download the <?= $subscriber_count ?> news <?= $subscriber_count === 1 ? 'subscriber' : 'subscribers' ?> (CSV)</a>.
      Download it again before every mailing, so people who unsubscribed are left out, and put each person's unsubscribe link in their email.
    <?php else: ?>
      Nobody has agreed to get news by email<?= $news_enabled ? ' yet' : ', because the box is turned off (<code>news.enabled</code>)' ?>.
    <?php endif; ?>
    Don't send news to accounts marked No: they signed up to track time.
  </p>
</section>
