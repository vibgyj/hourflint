<?php use App\Util; ?>
<section class="page-hero">
  <div class="site-wrap-narrow">
    <h1>Your account was deleted</h1>
    <p>Your Hourflint account and all of its time tracking data have been permanently deleted, and you've been signed out on this device. Other devices, apps and API tokens no longer have access.</p>
    <p>You can <a href="<?= Util::e($url('/auth/register')) ?>">register again</a> any time with the same email address. It starts as a new, empty account.</p>
  </div>
</section>
