<?php

declare(strict_types=1);

namespace App\Push;

/** Delivers one message to one device. FcmClient in production; a fake in tests. */
interface PushTransport
{
    public const SENT = 'sent';
    /** The device's push token is no longer valid (app uninstalled, data cleared): forget it. */
    public const GONE = 'gone';
    /** Anything else (network, quota, server error): keep the device and try next time. */
    public const FAILED = 'failed';

    /**
     * @param array<string, string> $data small key/value payload; no personal data
     * @return self::SENT|self::GONE|self::FAILED
     */
    public function send(string $platform, string $pushToken, array $data): string;
}
