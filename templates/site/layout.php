<?php

use App\Util;

$pageTitle = (string) ($page_title ?? 'Hourflint');
$metaDescription = (string) ($meta_description ?? '');
$ogType = (string) ($og_type ?? 'website');
$isHome = $template === 'home.php';
$homeLink = static fn(string $anchor): string => $isHome ? '#' . $anchor : $url('/') . '#' . $anchor;
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= Util::e($pageTitle) ?></title>
  <?php if ($metaDescription !== ''): ?>
    <meta name="description" content="<?= Util::e($metaDescription) ?>">
  <?php endif; ?>
  <?php if (!empty($noindex)): ?>
    <meta name="robots" content="noindex">
  <?php endif; ?>
  <?php if (!empty($canonical)): ?>
    <link rel="canonical" href="<?= Util::e((string) $canonical) ?>">
    <meta property="og:url" content="<?= Util::e((string) $canonical) ?>">
  <?php endif; ?>
  <meta property="og:site_name" content="Hourflint">
  <meta property="og:title" content="<?= Util::e($pageTitle) ?>">
  <meta property="og:description" content="<?= Util::e($metaDescription) ?>">
  <meta property="og:type" content="<?= Util::e($ogType) ?>">
  <meta property="og:image" content="<?= Util::e($absolute_url('/assets/og-image.jpg')) ?>">
  <meta property="og:image:width" content="1200">
  <meta property="og:image:height" content="630">
  <meta property="og:image:alt" content="Hourflint: track your time without the busywork. Free, open-source time tracker.">
  <meta name="twitter:card" content="summary_large_image">
  <meta name="twitter:image" content="<?= Util::e($absolute_url('/assets/og-image.jpg')) ?>">
  <meta name="theme-color" content="#4f46e5">
  <link rel="icon" href="<?= Util::e($url('/assets/favicon.svg')) ?>" type="image/svg+xml">
  <link rel="apple-touch-icon" href="<?= Util::e($url('/assets/apple-touch-icon.png')) ?>">
  <link rel="manifest" href="<?= Util::e($url('/assets/manifest.webmanifest')) ?>">
  <link rel="alternate" type="application/rss+xml" title="Hourflint blog" href="<?= Util::e($absolute_url('/blog/feed.xml')) ?>">
  <link rel="stylesheet" href="<?= Util::e($asset('/assets/site.css')) ?>">
  <?php if (!empty($json_ld)): ?>
    <script type="application/ld+json"><?= json_encode($json_ld, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
  <?php endif; ?>
</head>
<body class="site">
  <a class="skip-link" href="#content">Skip to content</a>
  <header class="site-header">
    <div class="site-wrap site-header-inner">
      <a class="site-brand" href="<?= Util::e($url('/')) ?>" aria-label="Hourflint home">
        <span class="site-brand-mark" aria-hidden="true"></span>Hourflint
      </a>
      <nav class="site-nav" aria-label="Main">
        <a href="<?= Util::e($homeLink('features')) ?>">Features</a>
        <a href="<?= Util::e($homeLink('how-it-works')) ?>">How it works</a>
        <a href="<?= Util::e($url('/blog')) ?>"<?= str_starts_with($template, 'blog') ? ' aria-current="page"' : '' ?>>Blog</a>
        <a href="https://github.com/vibgyj/hourflint" rel="noopener">GitHub</a>
      </nav>
      <div class="site-actions">
        <?php if (!empty($current_user)): ?>
          <a class="site-btn site-btn-primary" href="<?= Util::e($url('/')) ?>">Open app</a>
        <?php else: ?>
          <a class="site-link" href="<?= Util::e($url('/auth/login')) ?>">Log in</a>
          <a class="site-btn site-btn-primary" href="<?= Util::e($url('/auth/register')) ?>">Start free</a>
        <?php endif; ?>
      </div>
    </div>
  </header>

  <main id="content">
    <?php require __DIR__ . '/' . $template; ?>
  </main>

  <footer class="site-footer">
    <div class="site-wrap site-footer-inner">
      <div>
        <a class="site-brand" href="<?= Util::e($url('/')) ?>"><span class="site-brand-mark" aria-hidden="true"></span>Hourflint</a>
        <p class="site-muted">Free, open-source time tracking. MIT licensed.</p>
      </div>
      <nav class="site-footer-nav" aria-label="Footer">
        <a href="<?= Util::e($url('/blog')) ?>">Blog</a>
        <a href="<?= Util::e($absolute_url('/blog/feed.xml')) ?>">RSS</a>
        <a href="https://github.com/vibgyj/hourflint" rel="noopener">Source code</a>
        <a href="https://github.com/vibgyj/hourflint#json-api" rel="noopener">API</a>
        <a href="<?= Util::e($url('/auth/login')) ?>">Log in</a>
        <a href="<?= Util::e($url('/delete-account')) ?>">Delete account</a>
      </nav>
      <p class="site-muted site-copy">© <?= date('Y') ?> Hourflint</p>
    </div>
  </footer>
  <script src="<?= Util::e($asset('/assets/site.js')) ?>" defer></script>
</body>
</html>
