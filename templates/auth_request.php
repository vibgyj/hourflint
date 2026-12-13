<?php use App\Util; ?>
<section class="card auth-card">
  <h2><?= $purpose === 'register' ? 'Create account' : 'Sign in' ?></h2>
  <form method="post" action="<?= Util::e($purpose === 'register' ? $url('/auth/register') : $url('/auth/login')) ?>" class="stacked-form">
    <input type="hidden" name="_csrf" value="<?= Util::e($csrf_token) ?>">
    <?php if ($purpose === 'register'): ?>
      <input name="name" placeholder="Name" required>
    <?php endif; ?>
    <input type="email" name="email" placeholder="Email" required>
    <?php if (!empty($news_offer)): ?>
      <input type="hidden" name="news_offer" value="<?= Util::e($news_offer['id']) ?>">
      <label class="checkbox-row news-choice">
        <input type="checkbox" name="news" value="1">
        <span><?= Util::e($news_offer['label']) ?> <small><?= Util::e($news_offer['hint']) ?></small></span>
      </label>
    <?php endif; ?>
    <button type="submit">Send OTP</button>
  </form>
  <p class="muted">
    <?php if ($purpose === 'register'): ?>
      Already have an account? <a href="<?= Util::e($url('/auth/login')) ?>">Log in</a>
    <?php else: ?>
      New here? <a href="<?= Util::e($url('/auth/register')) ?>">Register</a>
    <?php endif; ?>
  </p>
</section>
