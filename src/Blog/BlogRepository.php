<?php

declare(strict_types=1);

namespace App\Blog;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Blog posts stored as Markdown files in content/blog/.
 *
 * File name: YYYY-MM-DD-the-slug.md (the date prefix is optional). Each file
 * starts with a front-matter block:
 *
 *   ---
 *   title: How to track time
 *   description: One or two sentences for search results and link previews.
 *   date: 2026-11-29
 *   updated: 2026-12-03        (optional)
 *   author: Hourflint          (optional)
 *   tags: time tracking, tips  (optional, comma separated)
 *   slug: custom-slug          (optional, defaults to the file name)
 *   draft: true                (optional, hides the post)
 *   ---
 *
 * Posts dated in the future stay hidden until that day (UTC), so they can be
 * uploaded ahead of time.
 */
final class BlogRepository
{
    /** @var list<array>|null */
    private ?array $posts = null;

    public function __construct(private readonly string $directory)
    {
    }

    /** Published posts, newest first, without rendered HTML. */
    public function all(): array
    {
        if ($this->posts !== null) {
            return $this->posts;
        }

        $posts = [];
        $today = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d');
        foreach (glob($this->directory . '/*.md') ?: [] as $file) {
            $post = self::parseFile($file);
            if ($post === null || $post['draft'] || $post['date']->format('Y-m-d') > $today) {
                continue;
            }
            $posts[$post['slug']] ??= $post; // first file wins on a slug clash
        }

        usort($posts, static fn(array $a, array $b): int => [$b['date'], $b['slug']] <=> [$a['date'], $a['slug']]);
        return $this->posts = array_values($posts);
    }

    /** A published post with its rendered 'html', or null. */
    public function find(string $slug): ?array
    {
        foreach ($this->all() as $post) {
            if ($post['slug'] === $slug) {
                $post['html'] = Markdown::toHtml($post['body']);
                return $post;
            }
        }
        return null;
    }

    public static function parseFile(string $file): ?array
    {
        $raw = file_get_contents($file);
        if ($raw === false) {
            return null;
        }
        $post = self::parse($raw, basename($file, '.md'));
        if ($post === null) {
            error_log('Hourflint: skipped blog post without valid front matter (title and date): ' . basename($file));
        }
        return $post;
    }

    public static function parse(string $raw, string $fileSlug): ?array
    {
        $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw) ?? $raw; // UTF-8 BOM
        if (!preg_match('/^---\s*\R(.*?)\R---\s*(?:\R|$)(.*)$/s', $raw, $m)) {
            return null;
        }

        $meta = [];
        foreach (preg_split('/\R/', $m[1]) ?: [] as $line) {
            if (preg_match('/^([A-Za-z_]+)\s*:\s*(.*)$/', trim($line), $kv)) {
                $meta[strtolower($kv[1])] = trim($kv[2], " \t\"'");
            }
        }

        $title = $meta['title'] ?? '';
        $date = self::date($meta['date'] ?? '');
        if ($title === '' || $date === null) {
            return null;
        }

        $slug = $meta['slug'] ?? preg_replace('/^\d{4}-\d{2}-\d{2}-/', '', $fileSlug);
        $slug = strtolower(trim((string) preg_replace('/[^A-Za-z0-9-]+/', '-', (string) $slug), '-'));
        if ($slug === '') {
            return null;
        }

        $body = trim($m[2]);
        $text = Markdown::toText($body);
        $description = $meta['description'] ?? '';
        if ($description === '') {
            $description = strlen($text) > 160 ? rtrim(substr($text, 0, 157)) . '…' : $text;
        }

        return [
            'slug' => $slug,
            'title' => $title,
            'description' => $description,
            'date' => $date,
            'updated' => self::date($meta['updated'] ?? ''),
            'author' => ($meta['author'] ?? '') !== '' ? $meta['author'] : 'Hourflint',
            'tags' => array_values(array_filter(array_map('trim', explode(',', trim($meta['tags'] ?? '', '[]'))), static fn(string $t): bool => $t !== '')),
            'draft' => in_array(strtolower($meta['draft'] ?? ''), ['true', 'yes', '1'], true),
            'reading_minutes' => max(1, (int) round(str_word_count($text) / 220)),
            'body' => $body,
        ];
    }

    private static function date(string $value): ?DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
        return $date !== false && $date->format('Y-m-d') === $value ? $date : null;
    }
}
