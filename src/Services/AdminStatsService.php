<?php

declare(strict_types=1);

namespace App\Services;

use App\Database;
use PDO;

/**
 * Totals across all accounts for the admin page. Returns counts only, never
 * names, email addresses or anything a user typed.
 *
 * "Active" means the user has a time entry that started in the period. Deleted
 * accounts leave no trace, so past numbers can go down.
 *
 * Auto-stop is only written to an entry when its user next opens the app, so a
 * timer someone walked away from stays "running" in the table. The totals
 * apply the user's limit themselves instead of counting it up to now.
 */
final class AdminStatsService
{
    public const RANGES = [7, 30, 90];
    public const DEFAULT_RANGE = 30;
    private const WEEKS = 8;

    /** Seconds after which a user's timer stops by itself; 0 = never. */
    private const AUTO_STOP_SECONDS = '(SELECT 60 * COALESCE(MAX(p.auto_stop_minutes), ' . PreferenceService::DEFAULT_AUTO_STOP_MINUTES . ')
        FROM user_preferences p WHERE p.user_id = e.user_id)';

    public function __construct(
        private readonly Database $db,
        private readonly VisitStatsService $visits
    ) {
    }

    /** Is this account listed in the admin.emails setting? */
    public static function isAdmin(?array $user, array $adminEmails): bool
    {
        $email = strtolower(trim((string) ($user['email'] ?? '')));
        return $email !== '' && in_array($email, array_map(static fn($e): string => strtolower(trim((string) $e)), $adminEmails), true);
    }

    public static function normalizeRange(mixed $value): int
    {
        return is_scalar($value) && in_array((int) $value, self::RANGES, true) ? (int) $value : self::DEFAULT_RANGE;
    }

    /** Everything the page shows for the last $days UTC days, today included. */
    public function overview(int $days, ?int $now = null): array
    {
        $now ??= time();
        $from = self::midnight($now) - ($days - 1) * 86400;

        return [
            'days' => $days,
            'totals' => [
                'users' => $this->scalar('SELECT COUNT(*) FROM users'),
                'seconds' => $this->trackedSeconds(0, $now, $now),
                'running' => $this->scalar(
                    'SELECT COUNT(*) FROM time_entries e WHERE e.ended_at_utc IS NULL
                     AND (' . self::AUTO_STOP_SECONDS . ' = 0 OR e.started_at_utc + ' . self::AUTO_STOP_SECONDS . ' > :now)',
                    [':now' => $now]
                ),
            ],
            'period' => $this->period($from, $now, $now),
            'visits' => $this->visits->summary(VisitStatsService::day($from), VisitStatsService::day($now)),
            'weeks' => $this->weeks($now),
        ];
    }

    /** The last weeks, newest first. Weeks start on Monday, UTC. */
    private function weeks(int $now): array
    {
        $monday = self::midnight($now) - ((int) gmdate('N', $now) - 1) * 86400;
        $weeks = [];
        for ($i = 0; $i < self::WEEKS; $i++) {
            $start = $monday - $i * 7 * 86400;
            $end = min($start + 7 * 86400 - 1, $now);
            $weeks[] = ['start_utc' => $start] + $this->period($start, $end, $now) + [
                'visits' => $this->visits->summary(VisitStatsService::day($start), VisitStatsService::day($end))['visits'],
            ];
        }
        return $weeks;
    }

    /** @return array{signups:int, activated:int, active:int, seconds:int} for $from to $to, both included */
    private function period(int $from, int $to, int $now): array
    {
        $range = [':from' => $from, ':to' => $to];
        return [
            'signups' => $this->scalar('SELECT COUNT(*) FROM users WHERE created_at_utc BETWEEN :from AND :to', $range),
            // Of those signups, how many have tracked anything since.
            'activated' => $this->scalar(
                'SELECT COUNT(*) FROM users u WHERE u.created_at_utc BETWEEN :from AND :to
                 AND EXISTS (SELECT 1 FROM time_entries e WHERE e.user_id = u.id)',
                $range
            ),
            'active' => $this->scalar('SELECT COUNT(DISTINCT user_id) FROM time_entries WHERE started_at_utc BETWEEN :from AND :to', $range),
            'seconds' => $this->trackedSeconds($from, $to, $now),
        ];
    }

    /** Length of the entries that started in the period; a running timer counts up to now or its auto-stop. */
    private function trackedSeconds(int $from, int $to, int $now): int
    {
        return $this->scalar(
            'SELECT COALESCE(SUM(CASE
                 WHEN e.ended_at_utc IS NOT NULL THEN e.ended_at_utc - e.started_at_utc
                 WHEN ' . self::AUTO_STOP_SECONDS . ' = 0 THEN :now - e.started_at_utc
                 ELSE MIN(:now - e.started_at_utc, ' . self::AUTO_STOP_SECONDS . ')
             END), 0) FROM time_entries e
             WHERE e.started_at_utc BETWEEN :from AND :to',
            [':now' => $now, ':from' => $from, ':to' => $to]
        );
    }

    private static function midnight(int $utc): int
    {
        return intdiv($utc, 86400) * 86400;
    }

    /** @param array<string, int> $params */
    private function scalar(string $sql, array $params = []): int
    {
        $stmt = $this->db->pdo()->prepare($sql);
        foreach ($params as $name => $value) {
            $stmt->bindValue($name, $value, PDO::PARAM_INT);
        }
        $stmt->execute();
        return (int) $stmt->fetchColumn();
    }
}
