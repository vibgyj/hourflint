<?php

declare(strict_types=1);

namespace App\Services;

use App\Database;
use PDO;

/**
 * Bearer tokens for the JSON API.
 *
 * A token is "hf_" plus 48 hex characters. Only its sha256 hash is stored, so
 * a leaked database does not leak usable tokens. Tokens are bound to the
 * user's session_version (see AuthService::sessionVersion), so "log out of
 * other devices" revokes them along with sessions and remember-me cookies.
 */
final class ApiTokenService
{
    public const PREFIX = 'hf_';

    /** last_used_at is only rewritten when older than this, to avoid a write per request. */
    private const TOUCH_INTERVAL_SECONDS = 300;

    public function __construct(
        private readonly Database $db,
        private readonly AuthService $auth
    ) {
    }

    /**
     * Creates a token and returns it in plain text (the only time it is available).
     *
     * @return array{id:int, token:string, name:string, prefix:string, created_at_utc:int}
     */
    public function create(int $userId, string $name): array
    {
        $name = trim($name);
        if ($name === '') {
            $name = 'API token';
        }
        $name = function_exists('mb_substr') ? mb_substr($name, 0, 80) : substr($name, 0, 80);

        $token = self::PREFIX . bin2hex(random_bytes(24));
        $prefix = substr($token, 0, strlen(self::PREFIX) + 6);
        $now = time();

        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO api_tokens (user_id, name, token_hash, token_prefix, session_version, created_at_utc, last_used_at_utc)
             VALUES (:user, :name, :hash, :prefix, :version, :created, NULL)'
        );
        $stmt->execute([
            ':user' => $userId,
            ':name' => $name,
            ':hash' => hash('sha256', $token),
            ':prefix' => $prefix,
            ':version' => $this->auth->sessionVersion($userId),
            ':created' => $now,
        ]);

        return [
            'id' => (int) $this->db->pdo()->lastInsertId(),
            'token' => $token,
            'name' => $name,
            'prefix' => $prefix,
            'created_at_utc' => $now,
        ];
    }

    /**
     * Resolves a plain token to its user, or null when the token is unknown,
     * malformed or was revoked by a session-version bump.
     *
     * @return array{user: array, token_id: int}|null
     */
    public function authenticate(string $token): ?array
    {
        if (!preg_match('/^hf_[0-9a-f]{48}$/', $token)) {
            return null;
        }

        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare('SELECT * FROM api_tokens WHERE token_hash = :hash');
        $stmt->execute([':hash' => hash('sha256', $token)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }

        $userId = (int) $row['user_id'];
        $user = $this->auth->findUserById($userId);
        if ($user === null || (int) $row['session_version'] !== $this->auth->sessionVersion($userId)) {
            $pdo->prepare('DELETE FROM api_tokens WHERE id = :id')->execute([':id' => $row['id']]);
            return null;
        }

        $now = time();
        if ($row['last_used_at_utc'] === null || (int) $row['last_used_at_utc'] < $now - self::TOUCH_INTERVAL_SECONDS) {
            $pdo->prepare('UPDATE api_tokens SET last_used_at_utc = :now WHERE id = :id')
                ->execute([':now' => $now, ':id' => $row['id']]);
        }

        return ['user' => $user, 'token_id' => (int) $row['id']];
    }

    /**
     * The user's working tokens. Tokens stamped with an older session_version
     * no longer authenticate, so they are deleted here rather than listed as
     * signed-in devices (authenticate() also deletes them, but only when used).
     *
     * @return list<array{id:int, name:string, prefix:string, created_at_utc:int, last_used_at_utc:?int}>
     */
    public function listForUser(int $userId): array
    {
        $pdo = $this->db->pdo();
        $version = $this->auth->sessionVersion($userId);
        $pdo->prepare('DELETE FROM api_tokens WHERE user_id = :user AND session_version <> :version')
            ->execute([':user' => $userId, ':version' => $version]);

        $stmt = $pdo->prepare(
            'SELECT id, name, token_prefix, created_at_utc, last_used_at_utc FROM api_tokens WHERE user_id = :user ORDER BY id DESC'
        );
        $stmt->execute([':user' => $userId]);

        return array_map(static fn(array $row): array => [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'prefix' => (string) $row['token_prefix'],
            'created_at_utc' => (int) $row['created_at_utc'],
            'last_used_at_utc' => $row['last_used_at_utc'] === null ? null : (int) $row['last_used_at_utc'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function revoke(int $userId, int $tokenId): bool
    {
        $stmt = $this->db->pdo()->prepare('DELETE FROM api_tokens WHERE id = :id AND user_id = :user');
        $stmt->execute([':id' => $tokenId, ':user' => $userId]);
        return $stmt->rowCount() > 0;
    }
}
