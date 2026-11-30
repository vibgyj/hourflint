<?php

declare(strict_types=1);

namespace App\Blog;

/**
 * Small, dependency-free Markdown renderer for blog posts.
 *
 * Supports: ATX headings (#..######, with id anchors), paragraphs, unordered
 * and ordered lists (one level), blockquotes, fenced code blocks, horizontal
 * rules, and inline **bold**, *italic*, `code`, [links](url) and
 * ![images](src).
 *
 * Raw HTML is always escaped, and link/image URLs are limited to http(s),
 * mailto, relative paths and #anchors, so a post cannot inject markup or
 * javascript: URLs.
 */
final class Markdown
{
    public static function toHtml(string $markdown): string
    {
        $lines = preg_split('/\r\n|\r|\n/', $markdown) ?: [];
        $html = [];
        $paragraph = [];
        $usedIds = [];
        $count = count($lines);

        $flushParagraph = static function () use (&$paragraph, &$html): void {
            if ($paragraph !== []) {
                $html[] = '<p>' . self::inline(implode("\n", $paragraph)) . '</p>';
                $paragraph = [];
            }
        };

        for ($i = 0; $i < $count; $i++) {
            $line = $lines[$i];
            $trimmed = trim($line);

            // Fenced code block.
            if (preg_match('/^```\s*([A-Za-z0-9_+-]*)\s*$/', $trimmed, $m)) {
                $flushParagraph();
                $code = [];
                for ($i++; $i < $count && trim($lines[$i]) !== '```'; $i++) {
                    $code[] = $lines[$i];
                }
                $class = $m[1] !== '' ? ' class="language-' . self::e($m[1]) . '"' : '';
                $html[] = '<pre><code' . $class . '>' . self::e(implode("\n", $code)) . '</code></pre>';
                continue;
            }

            if ($trimmed === '') {
                $flushParagraph();
                continue;
            }

            if (preg_match('/^(#{1,6})\s+(.+?)\s*#*$/', $trimmed, $m)) {
                $flushParagraph();
                $level = strlen($m[1]);
                $id = self::uniqueId(self::slugify($m[2]), $usedIds);
                $html[] = sprintf('<h%d id="%s">%s</h%d>', $level, self::e($id), self::inline($m[2]), $level);
                continue;
            }

            if (preg_match('/^(-{3,}|\*{3,}|_{3,})$/', $trimmed)) {
                $flushParagraph();
                $html[] = '<hr>';
                continue;
            }

            if (str_starts_with($trimmed, '>')) {
                $flushParagraph();
                $quote = [];
                for (; $i < $count && str_starts_with(trim($lines[$i]), '>'); $i++) {
                    $quote[] = preg_replace('/^>\s?/', '', trim($lines[$i]));
                }
                $i--;
                $html[] = '<blockquote>' . self::toHtml(implode("\n", $quote)) . '</blockquote>';
                continue;
            }

            if (preg_match('/^([-*+]|\d+[.)])\s+/', $trimmed, $m)) {
                $flushParagraph();
                $ordered = preg_match('/^\d/', $m[1]) === 1;
                $pattern = $ordered ? '/^\d+[.)]\s+(.*)$/' : '/^[-*+]\s+(.*)$/';
                $items = [];
                for (; $i < $count; $i++) {
                    $current = trim($lines[$i]);
                    if (preg_match($pattern, $current, $item)) {
                        $items[] = $item[1];
                    } elseif ($current !== '' && $items !== [] && preg_match('/^\s{2,}\S/', $lines[$i])) {
                        $items[count($items) - 1] .= ' ' . $current; // continuation line
                    } else {
                        break;
                    }
                }
                $i--;
                $tag = $ordered ? 'ol' : 'ul';
                $html[] = "<{$tag}>" . implode('', array_map(static fn(string $item): string => '<li>' . self::inline($item) . '</li>', $items)) . "</{$tag}>";
                continue;
            }

            $paragraph[] = $trimmed;
        }
        $flushParagraph();

        return implode("\n", $html);
    }

    /** Inline formatting on one block of text; everything else is escaped. */
    public static function inline(string $text): string
    {
        // Pull code spans out first so their contents are not formatted.
        $codes = [];
        $text = preg_replace_callback('/`([^`]+)`/', static function (array $m) use (&$codes): string {
            $codes[] = '<code>' . self::e($m[1]) . '</code>';
            return "\x00" . (count($codes) - 1) . "\x00";
        }, $text) ?? $text;

        $text = self::e($text);

        // Images, then links. Escaping has already turned & into &amp;, which
        // is what an href attribute wants.
        $text = preg_replace_callback('/!\[([^\]]*)\]\(([^)\s]+)\)/', static function (array $m): string {
            $src = self::safeUrl(html_entity_decode($m[2], ENT_QUOTES, 'UTF-8'));
            return $src === null ? $m[0] : '<img src="' . self::e($src) . '" alt="' . $m[1] . '" loading="lazy">';
        }, $text) ?? $text;
        $text = preg_replace_callback('/\[([^\]]+)\]\(([^)\s]+)\)/', static function (array $m): string {
            $href = self::safeUrl(html_entity_decode($m[2], ENT_QUOTES, 'UTF-8'));
            if ($href === null) {
                return $m[1];
            }
            $external = preg_match('#^https?://#i', $href) === 1;
            return '<a href="' . self::e($href) . '"' . ($external ? ' rel="noopener"' : '') . '>' . $m[1] . '</a>';
        }, $text) ?? $text;

        $text = preg_replace('/\*\*(.+?)\*\*/s', '<strong>$1</strong>', $text) ?? $text;
        $text = preg_replace('/(?<![\w*])\*(?!\s)(.+?)(?<!\s)\*(?![\w*])/s', '<em>$1</em>', $text) ?? $text;
        $text = preg_replace('/(?<![\w_])_(?!\s)(.+?)(?<!\s)_(?![\w_])/s', '<em>$1</em>', $text) ?? $text;

        // Two trailing spaces were trimmed away earlier, so a lone newline is a soft break.
        $text = str_replace("\n", ' ', $text);

        return preg_replace_callback('/\x00(\d+)\x00/',static fn(array $m): string => $codes[(int) $m[1]] ?? '', $text) ?? $text;
    }

    /** Plain text of a Markdown string (for descriptions and reading time). */
    public static function toText(string $markdown): string
    {
        $text = preg_replace('/```.*?```/s', ' ', $markdown) ?? $markdown;
        $text = preg_replace('/!\[[^\]]*\]\([^)]*\)/', ' ', $text) ?? $text;
        $text = preg_replace('/\[([^\]]+)\]\([^)]*\)/', '$1', $text) ?? $text;
        $text = preg_replace('/[#>*_`]+/', ' ', $text) ?? $text;
        return trim(preg_replace('/\s+/', ' ', $text) ?? $text);
    }

    public static function slugify(string $text): string
    {
        $text = strtolower(trim(preg_replace('/[^A-Za-z0-9]+/', '-', self::toText($text)) ?? '', '-'));
        return $text !== '' ? $text : 'section';
    }

    private static function uniqueId(string $id, array &$used): string
    {
        $candidate = $id;
        for ($n = 2; isset($used[$candidate]); $n++) {
            $candidate = $id . '-' . $n;
        }
        $used[$candidate] = true;
        return $candidate;
    }

    private static function safeUrl(string $url): ?string
    {
        $url = trim($url);
        if (preg_match('#^(https?://|mailto:|/|\#)#i', $url) || preg_match('#^[A-Za-z0-9._~-]+(/[A-Za-z0-9._~/-]*)?([?\#].*)?$#', $url)) {
            return $url;
        }
        return null;
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }
}
