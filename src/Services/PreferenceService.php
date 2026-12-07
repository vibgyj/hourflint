<?php

declare(strict_types=1);

namespace App\Services;

use App\Database;
use PDO;

/** Per-user preferences stored in user_preferences (NULL = default). */
final class PreferenceService
{
    /** Running timers stop on their own after this long, unless changed. */
    public const DEFAULT_AUTO_STOP_MINUTES = 240;
    public const MAX_AUTO_STOP_MINUTES = 1440;

    public function __construct(private readonly Database $db)
    {
    }

    /** @return array{history_range: string, auto_stop_minutes: int} */
    public function get(int $userId): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT history_range, auto_stop_minutes FROM user_preferences WHERE user_id = :user');
        $stmt->execute([':user' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        return [
            'history_range' => ReportService::normalizeRange($row['history_range'] ?? null),
            'auto_stop_minutes' => isset($row['auto_stop_minutes'])
                ? self::normalizeAutoStopMinutes((int) $row['auto_stop_minutes'])
                : self::DEFAULT_AUTO_STOP_MINUTES,
        ];
    }

    public function setHistoryRange(int $userId, string $range): void
    {
        $this->set($userId, 'history_range', ReportService::normalizeRange($range));
    }

    /** 0 turns auto-stop off; other values are clamped to 1..MAX minutes. */
    public function setAutoStopMinutes(int $userId, int $minutes): void
    {
        $this->set($userId, 'auto_stop_minutes', self::normalizeAutoStopMinutes($minutes));
    }

    public static function normalizeAutoStopMinutes(int $minutes): int
    {
        return $minutes <= 0 ? 0 : min($minutes, self::MAX_AUTO_STOP_MINUTES);
    }

    private function set(int $userId, string $column, string|int $value): void
    {
        // $column is one of the literals above, never user input.
        $this->db->pdo()->prepare("INSERT INTO user_preferences (user_id, {$column}) VALUES (:user, :value)"
            . " ON CONFLICT(user_id) DO UPDATE SET {$column} = excluded.{$column}")
            ->execute([':user' => $userId, ':value' => $value]);
    }
}
