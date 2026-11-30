<?php use App\Util; ?>
<?php
$requestPath = $purpose === 'register' ? '/auth/register' : '/auth/login';
$cooldown = (int) ($resend_cooldown_seconds ?? 60);
$remaining = max(0, (int) ($resend_remaining_seconds ?? 0));
$remainingLabel = sprintf('%d:%02d', intdiv($remaining, 60), $remaining % 60);
?>
<section class="card auth-card">
  <h2>Verify OTP</h2>
  <p class="muted">Check your email for a 6-digit code. It expires in 10 minutes.</p>
  <form method="post" action="<?= Util::e($purpose === 'register' ? $url('/auth/register/verify') : $url('/auth/login/verify')) ?>" class="stacked-form">
    <input type="hidden" name="_csrf" value="<?= Util::e($csrf_token) ?>">
    <input type="text" value="<?= Util::e((string) $email) ?>" readonly>
    <input name="code" inputmode="numeric" pattern="\d{6}" maxlength="6" placeholder="123456" required>
    <?php if ($purpose === 'login'): ?>
      <label class="checkbox-row">
        <input type="checkbox" name="remember_me" value="1">
        Remember me on this device for 30 days
      </label>
      <label class="checkbox-row">
        <input type="checkbox" name="logout_other_devices" value="1">
        Log out of all other active sessions
      </label>
    <?php endif; ?>
    <button type="submit">Verify</button>
  </form>
  <div class="muted otp-help">
    <p><strong>Didn't get the code?</strong></p>
    <ul>
      <li>Check your spam or junk folder. Codes usually arrive within a minute.</li>
      <li>Make sure <strong><?= Util::e((string) $email) ?></strong> is the right address.</li>
      <?php if ($cooldown > 0): ?>
        <li>You can request a new code <?= $cooldown >= 60 ? (int) ceil($cooldown / 60) . ' minute' . ($cooldown >= 120 ? 's' : '') : $cooldown . ' seconds' ?> after the last one.</li>
      <?php endif; ?>
    </ul>
    <?php if ((string) $email !== ''): ?>
      <form method="post" action="<?= Util::e($url($requestPath)) ?>" class="inline-form">
        <input type="hidden" name="_csrf" value="<?= Util::e($csrf_token) ?>">
        <input type="hidden" name="resend" value="1">
        <input type="hidden" name="email" value="<?= Util::e((string) $email) ?>">
        <?php if ($purpose === 'register'): ?>
          <input type="hidden" name="name" value="<?= Util::e((string) ($name ?? '')) ?>">
        <?php endif; ?>
        <button type="submit" class="link-button" data-resend-countdown="<?= $remaining ?>"<?= $remaining > 0 ? ' disabled' : '' ?>>
          Send a new code<span data-resend-label><?= $remaining > 0 ? ' (available in ' . $remainingLabel . ')' : '' ?></span>
        </button>
      </form>
    <?php endif; ?>
    <p><a href="<?= Util::e($url($requestPath)) ?>">Use a different email</a></p>
    <?php if ($purpose === 'login'): ?>
      <p>No account yet? <a href="<?= Util::e($url('/auth/register')) ?>">Register</a></p>
    <?php else: ?>
      <p>Already have an account? <a href="<?= Util::e($url('/auth/login')) ?>">Log in</a></p>
    <?php endif; ?>
  </div>
</section>
