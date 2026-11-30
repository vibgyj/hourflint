<?php
$x = static fn(string $v): string => htmlspecialchars($v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
echo '<?xml version="1.0" encoding="UTF-8"?>', "\n";
?>
<rss version="2.0" xmlns:atom="http://www.w3.org/2005/Atom">
  <channel>
    <title>Hourflint blog</title>
    <link><?= $x($site_url . 'blog') ?></link>
    <description>Notes on time tracking, focus and self-hosting.</description>
    <language>en</language>
    <atom:link href="<?= $x($feed_url) ?>" rel="self" type="application/rss+xml"/>
<?php if (!empty($posts)): ?>
    <lastBuildDate><?= $x($posts[0]['date']->format(DATE_RSS)) ?></lastBuildDate>
<?php endif; ?>
<?php foreach ($posts as $post): $link = $absolute_url('/blog/' . $post['slug']); ?>
    <item>
      <title><?= $x($post['title']) ?></title>
      <link><?= $x($link) ?></link>
      <guid isPermaLink="true"><?= $x($link) ?></guid>
      <pubDate><?= $x($post['date']->format(DATE_RSS)) ?></pubDate>
      <description><?= $x($post['description']) ?></description>
    </item>
<?php endforeach; ?>
  </channel>
</rss>
