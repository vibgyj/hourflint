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
      <thead><tr><th>Name</th><th>Email</th><th>Joined</th><th>Last tracked</th><th>Hours</th></tr></thead>
      <tbody>
        <?php foreach ($list['users'] as $row): ?>
          <tr>
            <td><?= Util::e($row['name']) ?></td>
            <td><?= Util::e($row['email']) ?></td>
            <td><?= Util::e(Util::utcToLocalDate($row['created_at_utc'], $timezone)) ?></td>
            <td><?= $row['last_tracked_utc'] === null ? '<span class="muted">Never</span>' : Util::e(Util::utcToLocalDate($row['last_tracked_utc'], $timezone)) ?></td>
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

  <p class="muted admin-note">These accounts signed up to track time, not to receive news. Sign-up doesn't ask for permission to send marketing email.</p>
</section>
