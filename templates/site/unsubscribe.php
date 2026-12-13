<?php use App\Util; ?>
<section class="page-hero">
  <div class="site-wrap-narrow">
    <?php if ($state === 'done'): ?>
      <h1>You're unsubscribed</h1>
      <p>We won't send you any more news by email. Your Hourflint account still works as before, and you'll still get the sign-in codes you ask for.</p>
      <?php if ($news_enabled): ?>
        <p>Changed your mind? You can turn news back on in <a href="<?= Util::e($url('/settings')) ?>#news">Settings</a>.</p>
      <?php endif; ?>
    <?php elseif ($state === 'confirm'): ?>
      <h1>Stop news emails?</h1>
      <p>You won't get any more news from us by email. Your Hourflint account isn't affected.</p>
      <form method="post" action="<?= Util::e($url('/unsubscribe')) ?>?t=<?= Util::e($token) ?>">
        <button type="submit" class="site-btn site-btn-primary site-btn-lg">Unsubscribe</button>
      </form>
    <?php else: ?>
      <h1>This link doesn't work</h1>
      <p>It may be incomplete, or the account has been deleted. Deleted accounts get no more news.</p>
      <p>If you have an account, <a href="<?= Util::e($url('/settings')) ?>#news">sign in and open Settings</a> to turn news off.<?php if ($contact_email !== ''): ?> You can also write to <a href="mailto:<?= Util::e($contact_email) ?>"><?= Util::e($contact_email) ?></a>.<?php endif; ?></p>
    <?php endif; ?>
  </div>
</section>
