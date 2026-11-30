<?php use App\Util; ?>
<article class="post">
  <header class="post-header site-wrap-narrow">
    <p class="post-meta">
      <a href="<?= Util::e($url('/blog')) ?>">Blog</a> ·
      <time datetime="<?= Util::e($post['date']->format('Y-m-d')) ?>"><?= Util::e($post['date']->format('F j, Y')) ?></time>
      · <?= (int) $post['reading_minutes'] ?> min read
    </p>
    <h1><?= Util::e($post['title']) ?></h1>
    <p class="post-lead"><?= Util::e($post['description']) ?></p>
    <?php if (!empty($post['tags'])): ?>
      <ul class="post-tags" aria-label="Tags">
        <?php foreach ($post['tags'] as $tag): ?><li><?= Util::e($tag) ?></li><?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </header>
  <div class="prose site-wrap-narrow">
    <?= $post['html'] /* rendered by App\Blog\Markdown, which escapes raw HTML */ ?>
  </div>
  <aside class="post-cta site-wrap-narrow">
    <h2>Try Hourflint</h2>
    <p>Free, open-source time tracking. Type a task, press start.</p>
    <a class="site-btn site-btn-primary" href="<?= Util::e($url('/auth/register')) ?>">Start tracking free</a>
  </aside>
</article>
<?php if (!empty($more_posts)): ?>
  <section class="section section-alt section-tight">
    <div class="site-wrap">
      <h2 class="more-title">More from the blog</h2>
      <div class="post-grid">
        <?php foreach ($more_posts as $post): ?>
          <?php require __DIR__ . '/post_card.php'; ?>
        <?php endforeach; ?>
      </div>
    </div>
  </section>
<?php endif; ?>
