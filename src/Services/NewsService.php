<?php

declare(strict_types=1);

namespace App\Services;

use App\Database;
use PDO;

/**
 * Who agreed to receive news by email, with a record of when, where and to
 * what wording. Nobody is subscribed until they tick the box themselves: an
 * account without a row in news_subscriptions has not agreed.
 *
 * The app sends no news itself. Admins export the subscribers, each with a
 * personal unsubscribe link, and send with a tool of their choice.
 */
final class NewsService
{
    public const SOURCE_SIGNUP = 'signup';
    public const SOURCE_SETTINGS = 'settings';
    public const SOURCE_DASHBOARD = 'dashboard';

    public function __construct(private readonly Database $db)
    {
    }

    public function isSubscribed(int $userId): bool
    {
        $stmt = $this->db->pdo()->prepare('SELECT subscribed FROM news_subscriptions WHERE user_id = :user');
        $stmt->execute([':user' => $userId]);
        return (int) $stmt->fetchColumn() === 1;
    }

    /** True once the user has said yes or no; they are not asked again after that. */
    public function hasAnswered(int $userId): bool
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT EXISTS (SELECT 1 FROM news_answers WHERE user_id = :user)
                 OR EXISTS (SELECT 1 FROM news_subscriptions WHERE user_id = :user)'
        );
        $stmt->execute([':user' => $userId]);
        return (int) $stmt->fetchColumn() === 1;
    }

    public function markAnswered(int $userId, ?int $now = null): void
    {
        $this->db->pdo()->prepare('INSERT INTO news_answers (user_id, answered_at_utc) VALUES (:user, :now) ON CONFLICT(user_id) DO NOTHING')
            ->execute([':user' => $userId, ':now' => $now ?? time()]);
    }

    /**
     * Records consent. Does nothing for someone already subscribed, so the
     * date of their original consent is kept. Subscribing again later keeps
     * the same token, so links in old emails go on working.
     */
    public function subscribe(int $userId, string $source, string $wording, ?int $now = null): void
    {
        $this->db->pdo()->prepare(
            'INSERT INTO news_subscriptions (user_id, subscribed, token, consented_at_utc, consent_source, consent_text)
             VALUES (:user, 1, :token, :now, :source, :text)
             ON CONFLICT(user_id) DO UPDATE SET subscribed = 1, consented_at_utc = excluded.consented_at_utc,
                 consent_source = excluded.consent_source, consent_text = excluded.consent_text, unsubscribed_at_utc = NULL
             WHERE subscribed = 0'
        )->execute([
            ':user' => $userId,
            ':token' => bin2hex(random_bytes(20)),
            ':now' => $now ?? time(),
            ':source' => $source,
            ':text' => $wording,
        ]);
    }

    public function unsubscribe(int $userId, ?int $now = null): void
    {
        $this->db->pdo()->prepare('UPDATE news_subscriptions SET subscribed = 0, unsubscribed_at_utc = :now WHERE user_id = :user AND subscribed = 1')
            ->execute([':now' => $now ?? time(), ':user' => $userId]);
    }

    /** The account an unsubscribe link belongs to, subscribed or not; null for an unknown link. */
    public function userIdForToken(mixed $token): ?int
    {
        if (!is_string($token) || !preg_match('/^[0-9a-f]{40}$/D', $token)) {
            return null;
        }
        $stmt = $this->db->pdo()->prepare('SELECT user_id FROM news_subscriptions WHERE token = :token');
        $stmt->execute([':token' => $token]);
        $userId = $stmt->fetchColumn();
        return $userId === false ? null : (int) $userId;
    }

    /** @return list<array{email:string, name:string, consented_at_utc:int, token:string}> current subscribers only */
    public function subscribers(): array
    {
        $rows = $this->db->pdo()->query(
            'SELECT u.email, u.name, n.consented_at_utc, n.token FROM news_subscriptions n
             JOIN users u ON u.id = n.user_id WHERE n.subscribed = 1 ORDER BY n.consented_at_utc, u.id'
        )->fetchAll(PDO::FETCH_ASSOC);

        return array_map(static fn(array $row): array => [
            'email' => (string) $row['email'],
            'name' => (string) $row['name'],
            'consented_at_utc' => (int) $row['consented_at_utc'],
            'token' => (string) $row['token'],
        ], $rows);
    }

    /** @param callable(string): string $unsubscribeUrl turns a token into a full URL */
    public function csv(callable $unsubscribeUrl): string
    {
        // Names are typed by users. A leading quote stops spreadsheets from
        // running one that looks like a formula. Emails are left alone: they
        // may start with + or -, and a changed one would be a wrong address.
        $safe = static fn(string $value): string => preg_match('/^[=+\-@\t\r]/', $value) ? "'" . $value : $value;

        $out = fopen('php://temp', 'r+');
        fputcsv($out, ['email', 'name', 'consented_at', 'unsubscribe_url'], ',', '"', '');
        foreach ($this->subscribers() as $row) {
            fputcsv($out, [
                $row['email'],
                $safe($row['name']),
                gmdate('Y-m-d\TH:i:s\Z', $row['consented_at_utc']),
                $unsubscribeUrl($row['token']),
            ], ',', '"', '');
        }
        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);
        return $csv;
    }
}
