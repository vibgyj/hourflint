<?php use App\Util; ?>
<section class="page-hero">
  <div class="site-wrap-narrow">
    <h1>Delete your Hourflint account</h1>
    <p>You can permanently delete your account and all of its data at any time. Deletion is immediate and can't be undone.</p>
  </div>
</section>
<div class="prose site-wrap-narrow">
  <h2>What gets deleted</h2>
  <ul>
    <li>Your profile: name, email address, timezone and theme.</li>
    <li>All of your categories, tasks and time entries.</li>
    <li>Your preferences, API tokens and "remember me" sign-ins. Every app, script or AI assistant using your account is signed out.</li>
    <li>Pending sign-in codes sent to your email address.</li>
  </ul>
  <p>Nothing is kept in a recycle bin. If you want a copy of your data, download it through the <a href="https://github.com/vibgyj/hourflint#json-api" rel="noopener">JSON API</a> (for example <code>GET /api/v1/entries</code>) before you delete.</p>
  <p>We send one last email to confirm the deletion. Server logs can record your IP address and the pages you requested for a short time, and mail logs record a masked form of your address (for example <code>j***@example.com</code>). These logs are rotated and are not linked to an account once it is deleted.</p>

  <h2>Delete from the website</h2>
  <ol>
    <li><a href="<?= Util::e($url('/auth/login')) ?>">Sign in</a> with the code we email you.</li>
    <li>Open <strong>Settings</strong> and scroll to <strong>Delete account</strong>.</li>
    <li>Type <code>DELETE</code> in the box and press <strong>Delete my account</strong>.</li>
  </ol>
  <p>You're signed out and see a confirmation page.</p>

  <h2>Delete from an app or the API</h2>
  <p>Apps built on Hourflint can delete your account from their settings. Developers can call <code>DELETE /api/v1/me</code> with your bearer token; it answers <code>204 No Content</code>.</p>

  <h2>If you can't sign in</h2>
  <p>Hourflint has no passwords: you sign in with a code sent to your email. If you still receive email at that address, <a href="<?= Util::e($url('/auth/login')) ?>">request a code</a> and follow the steps above.</p>
  <?php if (!empty($contact_email)): ?>
    <p>If you no longer have access to that email address, write to <a href="mailto:<?= Util::e((string) $contact_email) ?>"><?= Util::e((string) $contact_email) ?></a> and tell us which address the account uses. We'll ask for enough detail to be sure the account is yours before we delete it.</p>
  <?php else: ?>
    <p>If you no longer have access to that email address, contact the administrator of this Hourflint server and tell them which address the account uses.</p>
  <?php endif; ?>
</div>
