<?php

declare(strict_types=1);

namespace App\Mail;

final class NativeMailer implements Mailer
{
    public function __construct(
        private readonly string $fromAddress,
        private readonly string $fromName,
        private readonly ?string $logPath = null
    ) {
    }

    /** Domains reserved for documentation (RFC 2606); real recipients reject them. */
    private const RESERVED_DOMAINS = ['example.com', 'example.org', 'example.net', 'localhost'];

    private const LOG_MAX_BYTES = 1_048_576;

    public function configurationError(): ?string
    {
        $from = strtolower($this->stripNewlines($this->fromAddress));
        if ($from === '' || !filter_var($from, FILTER_VALIDATE_EMAIL)) {
            return 'mail.from_address "' . $from . '" is not a valid email address. Set it in config/local.php.';
        }
        $domain = substr($from, strrpos($from, '@') + 1);
        foreach (self::RESERVED_DOMAINS as $reserved) {
            if ($domain === $reserved || str_ends_with($domain, '.' . $reserved)) {
                return 'mail.from_address "' . $from . '" uses a placeholder domain that recipients reject. Set it to an address on your own domain in config/local.php.';
            }
        }
        return null;
    }

    public function send(string $to, string $subject, string $body): bool
    {
        $problem = $this->configurationError();
        if ($problem !== null) {
            error_log('Hourflint: ' . $problem);
            $this->log($this->stripNewlines($to), $this->stripNewlines($this->fromAddress), false, 'not sent: ' . $problem);
            return false;
        }

        $safeTo = $this->stripNewlines($to);
        $safeSubject = $this->stripNewlines($subject);
        $fromAddress = $this->stripNewlines($this->fromAddress);
        $fromName = $this->stripNewlines($this->fromName);

        $headers = [
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'From: ' . $fromName . ' <' . $fromAddress . '>',
            'Reply-To: ' . $fromAddress,
            'X-Mailer: PHP/' . phpversion(),
        ];

        // Envelope sender (Return-Path). Without it, cPanel/Exim uses the
        // account's system user, which breaks SPF/DMARC alignment.
        $params = filter_var($fromAddress, FILTER_VALIDATE_EMAIL) ? '-f' . $fromAddress : '';

        error_clear_last();
        $ok = $params !== ''
            ? mail($safeTo, $safeSubject, $body, implode("\r\n", $headers), $params)
            : mail($safeTo, $safeSubject, $body, implode("\r\n", $headers));

        $this->log($safeTo, $fromAddress, $ok, $ok ? null : (error_get_last()['message'] ?? null));

        return $ok;
    }

    /**
     * Records delivery attempts (never the message body, which contains the OTP).
     * mail() returning true only means the local MTA accepted the message;
     * check cPanel "Track Delivery" for what happened afterwards.
     */
    private function log(string $to, string $from, bool $ok, ?string $error): void
    {
        $line = json_encode([
            'at' => gmdate('c'),
            'transport' => 'mail',
            'to' => self::maskAddress($to),
            'from' => $from,
            'accepted_by_mta' => $ok,
            'error' => $error,
            'sendmail_path' => (string) ini_get('sendmail_path'),
        ], JSON_UNESCAPED_SLASHES);

        if ($this->logPath === null) {
            error_log('Hourflint mail: ' . $line);
            return;
        }

        $dir = dirname($this->logPath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        // Keep at most the current file plus one previous file of ~1 MB each.
        clearstatcache(true, $this->logPath);
        if (is_file($this->logPath) && (int) @filesize($this->logPath) >= self::LOG_MAX_BYTES) {
            @rename($this->logPath, $this->logPath . '.1');
        }
        if (@file_put_contents($this->logPath, $line . PHP_EOL, FILE_APPEND | LOCK_EX) === false) {
            error_log('Hourflint mail (could not write ' . $this->logPath . '): ' . $line);
        }
    }

    /** "vibgy@gmail.com" => "vi***@gmail.com": enough to troubleshoot, not a mailing list. */
    public static function maskAddress(string $address): string
    {
        $at = strrpos($address, '@');
        if ($at === false) {
            return '***';
        }
        $local = substr($address, 0, $at);
        $visible = strlen($local) > 2 ? substr($local, 0, 2) : substr($local, 0, 1);
        return $visible . '***' . substr($address, $at);
    }

    private function stripNewlines(string $value): string
    {
        return preg_replace('/[\r\n]+/', ' ', trim($value)) ?? '';
    }
}
