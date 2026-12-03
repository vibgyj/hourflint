<?php

declare(strict_types=1);

namespace App\Push;

use App\Database;
use PDO;

/**
 * Tells a user's devices that their data changed, so they refresh now.
 *
 * Changes are collected during the request (one message per user however many
 * changes) and sent by flush(), which Application runs after the response has
 * gone out, so pushing never slows a request down. The message carries no
 * data: the device fetches what changed through the API.
 */
final class PushService
{
    public const PLATFORMS = ['fcm'];

    /** @var array<int, true> */
    private array $pending = [];
    /** API token whose own requests caused the change: that device already knows. */
    private ?int $originTokenId = null;

    public function __construct(
        private readonly Database $db,
        private readonly ?PushTransport $transport,
    ) {
    }

    public function enabled(): bool
    {
        return $this->transport !== null;
    }

    public function register(int $userId, int $apiTokenId, string $platform, string $pushToken): void
    {
        $now = time();
        // A push token belongs to one app install: if it was registered before (another
        // account, or a previous sign-in), move it here.
        $this->db->pdo()->prepare(
            'INSERT INTO push_devices (user_id, api_token_id, platform, push_token, created_at_utc, updated_at_utc)
             VALUES (:user, :token, :platform, :push, :now, :now)
             ON CONFLICT(push_token) DO UPDATE SET user_id = excluded.user_id, api_token_id = excluded.api_token_id,
                 platform = excluded.platform, updated_at_utc = excluded.updated_at_utc'
        )->execute([':user' => $userId, ':token' => $apiTokenId, ':platform' => $platform, ':push' => $pushToken, ':now' => $now]);
    }

    public function unregister(int $userId, string $pushToken): bool
    {
        $stmt = $this->db->pdo()->prepare('DELETE FROM push_devices WHERE user_id = :user AND push_token = :push');
        $stmt->execute([':user' => $userId, ':push' => $pushToken]);
        return $stmt->rowCount() > 0;
    }

    /** Skip the device that made this request's changes. */
    public function setOrigin(?int $apiTokenId): void
    {
        $this->originTokenId = $apiTokenId;
    }

    public function changed(int $userId): void
    {
        if ($this->transport !== null) {
            $this->pending[$userId] = true;
        }
    }

    public function hasPending(): bool
    {
        return $this->pending !== [];
    }

    /** Sends the collected changes. @return int messages sent */
    public function flush(): int
    {
        if ($this->transport === null || $this->pending === []) {
            return 0;
        }
        $users = array_keys($this->pending);
        $this->pending = [];

        $placeholders = implode(',', array_fill(0, count($users), '?'));
        // Only devices whose token is still valid: "log out of other devices" bumps
        // session_version, which makes older tokens (and their devices) stale.
        $stmt = $this->db->pdo()->prepare(
            "SELECT d.id, d.platform, d.push_token, d.api_token_id
             FROM push_devices d
             JOIN api_tokens t ON t.id = d.api_token_id
             LEFT JOIN user_security s ON s.user_id = d.user_id
             WHERE d.user_id IN ($placeholders) AND t.session_version = COALESCE(s.session_version, 0)"
        );
        $stmt->execute($users);

        $sent = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $device) {
            if ($this->originTokenId !== null && (int) $device['api_token_id'] === $this->originTokenId) {
                continue;
            }
            try {
                $result = $this->transport->send((string) $device['platform'], (string) $device['push_token'], ['type' => 'changed']);
            } catch (\Throwable $e) {
                error_log('Hourflint push: ' . $e->getMessage());
                return $sent; // Misconfigured: every other send would fail the same way.
            }
            if ($result === PushTransport::SENT) {
                $sent++;
            } elseif ($result === PushTransport::GONE) {
                $this->db->pdo()->prepare('DELETE FROM push_devices WHERE id = :id')->execute([':id' => $device['id']]);
            }
        }
        return $sent;
    }
}
