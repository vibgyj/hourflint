<?php

declare(strict_types=1);

namespace App\Site;

/**
 * Copy shared by the landing page, its JSON-LD and /llms.txt, so search
 * engines, AI assistants and people all read the same answers.
 */
final class SiteContent
{
    public const GITHUB_URL = 'https://github.com/vibgyj/hourflint';

    public const SUMMARY = 'Hourflint is a free, open-source time tracker. Type a category and a task, press start, and see where your hours go with daily, weekly and monthly reports. Use the hosted version or host it yourself.';

    /**
     * Frequently asked questions as plain text (no HTML), shown on the home
     * page, in its FAQPage JSON-LD and in /llms.txt.
     *
     * @return list<array{q: string, a: string}>
     */
    public static function faq(): array
    {
        return [
            [
                'q' => 'Is Hourflint free?',
                'a' => 'Yes. The hosted version is free to use, and the source code is MIT licensed, so you can run, change and host it yourself at no cost.',
            ],
            [
                'q' => 'Can I host Hourflint myself?',
                'a' => 'Yes. Hourflint is plain PHP 8.2 with a single SQLite file. There is no build step and no database server to run, so it works on inexpensive shared hosting. A Dockerfile is included if you prefer containers.',
            ],
            [
                'q' => 'Do I need a password?',
                'a' => 'No. You sign in with a one-time code sent to your email address, so there is no password to remember or leak.',
            ],
            [
                'q' => 'Can I run more than one timer at once?',
                'a' => 'No. Hourflint runs one timer at a time. Starting a timer for another task stops the running one, so your hours never double-count.',
            ],
            [
                'q' => 'What if I forget to start the timer?',
                'a' => 'Add the entry afterwards with its start and end time, or edit an existing entry. Reports update straight away.',
            ],
            [
                'q' => 'Does Hourflint work with AI assistants like Claude?',
                'a' => 'Yes. Hourflint has a built-in MCP (Model Context Protocol) server at /mcp. Create an API token under Settings, add the server to Claude, Cursor or another MCP client, and ask it to start timers or summarise your week.',
            ],
            [
                'q' => 'Is there an API?',
                'a' => 'Yes. A JSON API at /api/v1 lets scripts start and stop timers, manage entries and read reports, using bearer tokens created under Settings.',
            ],
        ];
    }
}
