<?php
$x = static fn(string $v): string => htmlspecialchars($v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
echo '<?xml version="1.0" encoding="UTF-8"?>', "\n";
?>
<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
<?php foreach ($urls as $entry): ?>
  <url>
    <loc><?= $x($entry['loc']) ?></loc>
<?php if ($entry['lastmod'] !== null): ?>
    <lastmod><?= $x($entry['lastmod']) ?></lastmod>
<?php endif; ?>
  </url>
<?php endforeach; ?>
</urlset>
