<?php

declare(strict_types=1);

namespace App\Site;

use Closure;

/**
 * Builds /llms.txt and /llms-full.txt (https://llmstxt.org): a Markdown
 * overview of the site for AI assistants and answer engines.
 */
final class LlmsText
{
    /**
     * @param list<array> $posts     Published blog posts, newest first (BlogRepository::all()).
     * @param Closure(string): string $absoluteUrl
     */
    public function __construct(
        private readonly array $posts,
        private readonly Closure $absoluteUrl,
    ) {
    }

    /** The short index: summary, key facts and links. */
    public function index(): string
    {
        $u = $this->absoluteUrl;
        $gh = SiteContent::GITHUB_URL;

        $lines = [
            '# Hourflint',
            '',
            '> ' . SiteContent::SUMMARY,
            '',
            'Key facts:',
            '',
            '- Free to use online at ' . $u('/') . ', and MIT licensed open source.',
            '- Self-hostable: plain PHP 8.2 and a single SQLite file, no build step, runs on shared hosting.',
            '- Work is organised as categories that contain tasks. One timer runs at a time; starting another task stops the running one.',
            '- Reports show time by category and task for any day, week or month, in the user\'s timezone.',
            '- Passwordless sign-in with a one-time email code.',
            '- JSON API at `/api/v1` and a built-in MCP server at `/mcp` for AI assistants (Claude, Cursor and others), both using bearer tokens created under Settings.',
            '',
            '## Product',
            '',
            '- [Home](' . $u('/') . '): what Hourflint does, features and FAQ',
            '- [Create a free account](' . $u('/auth/register') . '): start tracking on the hosted version',
            '- [Full text for LLMs](' . $u('/llms-full.txt') . '): this file plus the FAQ and every blog post in Markdown',
            '',
            '## Docs',
            '',
            '- [README](' . $gh . '#readme): features, setup and deployment',
            '- [JSON API](' . $gh . '#json-api): authentication and endpoints',
            '- [MCP server](' . $gh . '#mcp-server-ai-assistants): connect Claude, Cursor and other MCP clients',
            '- [Source code](' . $gh . '): MIT licensed',
            '',
        ];

        if ($this->posts !== []) {
            $lines[] = '## Blog';
            $lines[] = '';
            foreach ($this->posts as $post) {
                $lines[] = '- [' . $post['title'] . '](' . $u('/blog/' . $post['slug']) . '): ' . $post['description'];
            }
            $lines[] = '';
        }

        $lines[] = '## Optional';
        $lines[] = '';
        $lines[] = '- [RSS feed](' . $u('/blog/feed.xml') . '): new blog posts';
        $lines[] = '- [Sitemap](' . $u('/sitemap.xml') . ')';
        $lines[] = '';

        return implode("\n", $lines);
    }

    /** The index followed by the FAQ and the full Markdown of every post. */
    public function full(): string
    {
        $u = $this->absoluteUrl;
        $out = rtrim($this->index()) . "\n\n## Frequently asked questions\n\n";
        foreach (SiteContent::faq() as $item) {
            $out .= '### ' . $item['q'] . "\n\n" . $item['a'] . "\n\n";
        }

        foreach ($this->posts as $post) {
            $date = ($post['updated'] ?? $post['date'])->format('Y-m-d');
            $out .= "---\n\n## " . $post['title'] . "\n\n"
                . 'Source: ' . $u('/blog/' . $post['slug']) . "\n"
                . 'Published: ' . $post['date']->format('Y-m-d') . ($date !== $post['date']->format('Y-m-d') ? ' (updated ' . $date . ')' : '') . "\n\n"
                . self::demoteHeadings($post['body']) . "\n\n";
        }

        return rtrim($out) . "\n";
    }

    /** Shifts Markdown headings down two levels so posts nest under their "## Title". */
    private static function demoteHeadings(string $markdown): string
    {
        $inFence = false;
        $lines = preg_split('/\R/', $markdown) ?: [];
        foreach ($lines as $i => $line) {
            if (preg_match('/^\s*(```|~~~)/', $line)) {
                $inFence = !$inFence;
                continue;
            }
            if (!$inFence && preg_match('/^(#{1,4})(\s+.*)$/', $line, $m)) {
                $lines[$i] = '##' . $m[1] . $m[2];
            }
        }
        return implode("\n", $lines);
    }
}
