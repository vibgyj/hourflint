<?php use App\Util; ?>
<article class="post-card">
  <p class="post-meta"><time datetime="<?= Util::e($post['date']->format('Y-m-d')) ?>"><?= Util::e($post['date']->format('M j, Y')) ?></time> · <?= (int) $post['reading_minutes'] ?> min read</p>
  <h3><a href="<?= Util::e($url('/blog/' . $post['slug'])) ?>"><?= Util::e($post['title']) ?></a></h3>
  <p><?= Util::e($post['description']) ?></p>
</article>
