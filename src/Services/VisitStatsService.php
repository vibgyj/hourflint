<?php

declare(strict_types=1);

namespace App\Services;

use App\Database;
use PDO;

/**
 * Anonymous visit counts for the public pages (landing page, blog, sign-in).
 *
 * Each request only adds to daily totals in visit_stats. The IP address and
 * user agent are never stored; the user agent is reduced to a short label
 * first. Since totals can't be traced back to a person, there is nothing to
 * delete when an account is deleted.
 */
final class VisitStatsService
{
    public const UNKNOWN = 'Unknown';

    /** Breakdowns counted once per visit. 'page' is counted on every view. */
    public const VISIT_METRICS = ['device', 'platform', 'browser', 'country'];

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * The path to count a view under, or null for paths that are not counted.
     * Only known public pages qualify, so odd URLs can't fill the table.
     */
    public static function page(string $path): ?string
    {
        if (in_array($path, ['/', '/blog', '/delete-account', '/auth/login', '/auth/register'], true)
            || preg_match('#^/blog/[a-z0-9][a-z0-9-]*$#D', $path)) {
            return $path;
        }
        return null;
    }

    /** Crawlers, link previews, monitors and scripts. No user agent counts as a bot. (CUBOT is a phone brand.) */
    public static function isBot(string $userAgent): bool
    {
        return trim($userAgent) === '' || preg_match(
            '/(?<!cu)bot(?:\b|_)|crawl|spider|slurp|preview|facebookexternalhit|whatsapp|headless|lighthouse|monitor|uptime|pingdom|curl|wget|python|java\/|go-http|okhttp|libwww|httpclient|axios|node-fetch|perplexity|chatgpt|claude-|gpt/i',
            $userAgent
        ) === 1;
    }

    /**
     * Best guess from the user agent. iPads usually claim to be Macs, so most
     * of them are counted as macOS desktops.
     *
     * @return array{device:string, platform:string, browser:string}
     */
    public static function classify(string $userAgent): array
    {
        $has = static fn(string $pattern): bool => preg_match('/' . $pattern . '/i', $userAgent) === 1;

        // Order matters: Android says "Linux", iPhones say "like Mac OS X",
        // and nearly every browser says "Chrome" and "Safari".
        $platform = match (true) {
            $has('iPhone|iPad|iPod') => 'iOS',
            $has('Android') => 'Android',
            $has('Windows') => 'Windows',
            $has('Macintosh|Mac OS X') => 'macOS',
            $has('CrOS') => 'ChromeOS',
            $has('Linux|X11') => 'Linux',
            default => 'Other',
        };
        $device = match (true) {
            $has('iPad|Tablet'), $platform === 'Android' && !$has('Mobile') => 'Tablet',
            $has('Mobi|iPhone|iPod|Android') => 'Mobile',
            default => 'Desktop',
        };
        $browser = match (true) {
            $has('Edg(e|A|iOS)?\/') => 'Edge',
            $has('OPR\/|Opera|OPiOS\/') => 'Opera',
            $has('SamsungBrowser\/') => 'Samsung Internet',
            $has('Firefox\/|FxiOS\/') => 'Firefox',
            $has('Chrome\/|CriOS\/|Chromium\/') => 'Chrome',
            $has('Safari\/') => 'Safari',
            default => 'Other',
        };

        return ['device' => $device, 'platform' => $platform, 'browser' => $browser];
    }

    /**
     * Two-letter country code worked out by the web server or CDN: Cloudflare's
     * CF-IPCountry header, or Apache's GeoIP / MaxMind module. The app does no
     * IP lookup of its own.
     */
    public static function country(array $server): string
    {
        foreach (['GEOIP_COUNTRY_CODE', 'MM_COUNTRY_CODE', 'HTTP_CF_IPCOUNTRY'] as $key) {
            $code = strtoupper(trim((string) ($server[$key] ?? '')));
            // Cloudflare sends XX when it doesn't know (and T1 for Tor).
            if (preg_match('/^[A-Z]{2}$/D', $code) && $code !== 'XX') {
                return $code;
            }
        }
        return self::UNKNOWN;
    }

    /** Would record() count this request? */
    public static function isCounted(string $path, array $server): bool
    {
        return self::page($path) !== null && !self::isBot((string) ($server['HTTP_USER_AGENT'] ?? ''));
    }

    /**
     * Counts one page view and, when $newVisit is true, one visit.
     *
     * @return bool false when the request was not counted
     */
    public function record(string $path, array $server, bool $newVisit, ?int $now = null): bool
    {
        if (!self::isCounted($path, $server)) {
            return false;
        }

        $counts = [['page', self::page($path)]];
        if ($newVisit) {
            foreach (self::classify((string) $server['HTTP_USER_AGENT']) + ['country' => self::country($server)] as $metric => $value) {
                $counts[] = [$metric, $value];
            }
        }

        $day = self::day($now ?? time());
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                'INSERT INTO visit_stats (day, metric, value, total) VALUES (:day, :metric, :value, 1)
                 ON CONFLICT(day, metric, value) DO UPDATE SET total = total + 1'
            );
            foreach ($counts as [$metric, $value]) {
                $stmt->execute([':day' => $day, ':metric' => $metric, ':value' => $value]);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return true;
    }

    /** UTC day, the key visits are grouped by. */
    public static function day(int $utc): string
    {
        return gmdate('Y-m-d', $utc);
    }

    /**
     * Totals for UTC days $fromDay to $toDay, both included. Every visit has
     * exactly one device, so the device rows add up to the number of visits.
     *
     * @return array{visits:int, views:int, breakdowns:array<string, list<array{value:string, total:int}>>}
     */
    public function summary(string $fromDay, string $toDay): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT metric, value, SUM(total) AS views FROM visit_stats
             WHERE day BETWEEN :from AND :to GROUP BY metric, value ORDER BY views DESC, value'
        );
        $stmt->execute([':from' => $fromDay, ':to' => $toDay]);

        $breakdowns = array_fill_keys(['page', ...self::VISIT_METRICS], []);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $breakdowns[$row['metric']][] = ['value' => (string) $row['value'], 'total' => (int) $row['views']];
        }
        return [
            'visits' => array_sum(array_column($breakdowns['device'], 'total')),
            'views' => array_sum(array_column($breakdowns['page'], 'total')),
            'breakdowns' => $breakdowns,
        ];
    }
}
