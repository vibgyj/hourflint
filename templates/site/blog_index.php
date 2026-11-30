<?php use App\Util; ?>
<section class="page-hero">
  <div class="site-wrap">
    <h1>Blog</h1>
    <p>Notes on time tracking, focus and self-hosting. <a href="<?= Util::e((string) $feed_url) ?>">Subscribe via RSS</a>.</p>
  </div>
</section>
<section class="section section-tight">
  <div class="site-wrap">
    <?php if (empty($posts)): ?>
      <p class="site-muted">No posts yet. Check back soon.</p>
    <?php else: ?>
      <div class="post-grid">
        <?php foreach ($posts as $post): ?>
          <?php require __DIR__ . '/post_card.php'; ?>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>
</section>
