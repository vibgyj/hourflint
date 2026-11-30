<?php

declare(strict_types=1);

namespace App\Mail;

interface Mailer
{
    public function send(string $to, string $subject, string $body): bool;

    /**
     * Returns a description of a configuration problem that would make every
     * send fail or be rejected downstream, or null when the mailer looks usable.
     */
    public function configurationError(): ?string;
}
