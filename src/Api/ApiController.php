<?php

declare(strict_types=1);

namespace App\Api;

use App\Database;
use App\Services\ApiTokenService;
use App\Services\AuthService;
use App\Services\PreferenceService;
use App\Services\ReportService;
use App\Services\WorkService;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use PDOException;

/**
 * JSON API, version 1 (mounted at /api/v1).
 *
 * The controller is HTTP-agnostic: handle() takes the already-parsed request
 * and returns [status, body]. Application::serveApi() does the actual I/O, so
 * tests can drive the API without a web server.
 *
 * Conventions:
 * - Authentication: "Authorization: Bearer hf_..." (see ApiTokenService).
 *   The web app's own pages may instead use their sign-in session; the
 *   caller resolves that (and checks CSRF) and passes the user id in.
 * - Times in responses are UTC ISO 8601 ("2026-11-29T14:05:00Z"). Times in
 *   requests may be ISO 8601 with an offset or Z, or Unix seconds.
 * - Errors: {"error": {"code": "...", "message": "..."}} with a 4xx status.
 */
final class ApiController
{
    public const VERSION = '1';

    /** Clients may be slightly ahead of the server clock. */
    private const FUTURE_SKEW_SECONDS = 120;

    public function __construct(
        private readonly Database $db,
        private readonly AuthService $auth,
        private readonly WorkService $work,
        private readonly ReportService $reports,
        private readonly ApiTokenService $tokens,
        private readonly PreferenceService $prefs
    ) {
    }

    /**
     * @param string $path path below the app base, starting with /api/v1
     * @param int|null $sessionUserId signed-in user of a browser session, used
     *        only when no bearer token is given. The caller must already have
     *        verified the session and, for writes, its CSRF token.
     * @return array{0: int, 1: array|null} HTTP status and JSON body (null for 204)
     */
    public function handle(string $method, string $path, array $query, array $body, ?string $bearer, string $ip = '', string $userAgent = '', ?int $sessionUserId = null): array
    {
        try {
            return $this->dispatch(strtoupper($method), rtrim($path, '/') ?: '/', $query, $body, $bearer, $ip, $userAgent, $sessionUserId);
        } catch (ApiException $e) {
            return [$e->status, self::error($e->errorCode, $e->getMessage())];
        } catch (PDOException $e) {
            throw $e;
        } catch (\RuntimeException $e) {
            // Validation errors raised by the services.
            $message = $e->getMessage();
            if (stripos($message, 'already') !== false) {
                return [409, self::error('conflict', $message)];
            }
            if (stripos($message, 'not found') !== false) {
                return [404, self::error('not_found', $message)];
            }
            return [422, self::error('invalid', $message)];
        }
    }

    private function dispatch(string $method, string $path, array $query, array $body, ?string $bearer, string $ip, string $userAgent, ?int $sessionUserId): array
    {
        if (!str_starts_with($path . '/', '/api/v1/')) {
            throw new ApiException(404, 'not_found', 'Unknown API version.');
        }
        $route = substr($path, strlen('/api/v1')) ?: '/';

        // Public endpoints.
        if ($route === '/') {
            $this->allow($method, ['GET']);
            return [200, ['name' => 'Hourflint API', 'version' => self::VERSION]];
        }
        if ($route === '/auth/request-code') {
            $this->allow($method, ['POST']);
            return $this->requestCode($body, $ip, $userAgent);
        }
        if ($route === '/auth/verify-code') {
            $this->allow($method, ['POST']);
            return $this->verifyCode($body);
        }

        $session = $this->authenticate($bearer, $sessionUserId);
        $user = $session['user'];
        $userId = (int) $user['id'];
        // Timer start and stop may carry a past time, so they apply auto-stop
        // themselves, as of that time.
        if ($route !== '/timer/start' && $route !== '/timer/stop') {
            $this->work->applyAutoStop($userId);
        }

        if ($route === '/auth/logout') {
            $this->allow($method, ['POST']);
            if ($session['token_id'] === null) {
                throw new ApiException(400, 'bad_request', 'Browser sessions sign out with POST /logout, not the API.');
            }
            $this->tokens->revoke($userId, $session['token_id']);
            return [204, null];
        }

        // Signed-in devices, for a client's own settings screen.
        // A browser session (token_id null) may list tokens but not revoke them:
        // Settings → API tokens already revokes them server-side behind the
        // page's own form, and keeping DELETE bearer-only means a script on a
        // signed-in page cannot quietly sign the user's devices out.
        if ($route === '/tokens') {
            $this->allow($method, ['GET']);
            return [200, ['tokens' => array_map(
                static fn(array $row): array => self::token($row, $session['token_id']),
                $this->tokens->listForUser($userId)
            )]];
        }
        if (preg_match('#^/tokens/(\d+)$#', $route, $m)) {
            $this->allow($method, ['DELETE']);
            if ($session['token_id'] === null) {
                throw new ApiException(403, 'forbidden', 'Revoke tokens from Settings, or with a bearer token.');
            }
            // Scoped to the user, so another user's id is a 404 like an unknown one.
            if (!$this->tokens->revoke($userId, (int) $m[1])) {
                throw new ApiException(404, 'not_found', 'Token not found.');
            }
            // Revoking the token making the call is the same as POST /auth/logout.
            return [204, null];
        }

        if ($route === '/me') {
            $this->allow($method, ['GET', 'PATCH', 'DELETE']);
            if ($method === 'DELETE') {
                if ($session['token_id'] === null) {
                    // The web app deletes accounts from Settings, behind a typed confirmation.
                    throw new ApiException(403, 'forbidden', 'Delete your account from Settings, or with a bearer token.');
                }
                // Permanent. Every token for the user goes with the account.
                $this->auth->deleteAccount($userId);
                return [204, null];
            }
            if ($method === 'PATCH') {
                $user = $this->updateMe($user, $body);
            }
            return [200, ['user' => self::user($user), 'preferences' => $this->prefs->get($userId)]];
        }

        if ($route === '/history') {
            $this->allow($method, ['GET']);
            // Reading never changes the saved range; PATCH /me history_range does.
            $range = array_key_exists('range', $query)
                ? self::range($query['range'], 'range')
                : $this->prefs->get($userId)['history_range'];
            $history = $this->reports->history($userId, $range);
            return [200, [
                'timezone' => (string) $user['timezone'],
                'range' => $history['range'],
                'start' => self::time((int) $history['start_utc']),
                'end' => self::time((int) $history['end_utc']),
            ] + self::tree($history, true)];
        }

        if ($route === '/categories') {
            $this->allow($method, ['GET', 'POST']);
            if ($method === 'GET') {
                return [200, ['categories' => array_map([self::class, 'category'], $this->work->listCategories($userId, self::recentFirst($query)))]];
            }
            $id = $this->work->createCategory($userId, self::string($body, 'name'));
            return [201, ['category' => self::category($this->work->findCategory($userId, $id))]];
        }
        if (preg_match('#^/categories/(\d+)$#', $route, $m)) {
            $this->allow($method, ['GET', 'PATCH', 'DELETE']);
            $id = (int) $m[1];
            $category = $this->work->findCategory($userId, $id) ?? throw new ApiException(404, 'not_found', 'Category not found.');
            if ($method === 'PATCH') {
                $this->work->renameCategory($userId, $id, self::string($body, 'name'));
                $category = $this->work->findCategory($userId, $id);
            } elseif ($method === 'DELETE') {
                $this->work->deleteCategory($userId, $id);
                return [204, null];
            }
            return [200, ['category' => self::category($category)]];
        }

        if ($route === '/tasks') {
            $this->allow($method, ['GET', 'POST']);
            if ($method === 'GET') {
                $categoryId = self::optionalInt($query, 'category_id');
                return [200, ['tasks' => array_map([self::class, 'task'], $this->work->listTasks($userId, $categoryId, self::recentFirst($query)))]];
            }
            $categoryId = self::optionalInt($body, 'category_id');
            if ($categoryId !== null) {
                $this->work->findCategory($userId, $categoryId) ?? throw new ApiException(404, 'not_found', 'Category not found.');
                $id = $this->work->createTask($userId, $categoryId, self::string($body, 'name'));
            } else {
                // Find-or-create by names, the same way the web timer composer works.
                $id = $this->work->resolveOrCreateTask($userId, self::string($body, 'category_name'), self::string($body, 'name'));
            }
            return [201, ['task' => self::task($this->work->findTask($userId, $id))]];
        }
        if (preg_match('#^/tasks/(\d+)$#', $route, $m)) {
            $this->allow($method, ['GET', 'PATCH', 'DELETE']);
            $id = (int) $m[1];
            $task = $this->work->findTask($userId, $id) ?? throw new ApiException(404, 'not_found', 'Task not found.');
            if ($method === 'PATCH') {
                $this->work->renameTask($userId, $id, self::string($body, 'name'));
                $task = $this->work->findTask($userId, $id);
            } elseif ($method === 'DELETE') {
                $this->work->deleteTask($userId, $id);
                return [204, null];
            }
            return [200, ['task' => self::task($task)]];
        }

        if ($route === '/timer') {
            $this->allow($method, ['GET']);
            return [200, $this->timerState($userId)];
        }
        if ($route === '/timer/start') {
            $this->allow($method, ['POST']);
            $at = $this->optionalPastTime($body, 'started_at');
            $this->work->applyAutoStop($userId, $at);
            $taskId = self::optionalInt($body, 'task_id');
            if ($taskId === null) {
                $taskId = $this->work->resolveOrCreateTask($userId, self::string($body, 'category_name'), self::string($body, 'task_name'));
            }
            // Starting while another task runs switches to the new task.
            $this->work->resumeTask($userId, $taskId, $at);
            return [200, $this->timerState($userId)];
        }
        if ($route === '/timer/stop') {
            $this->allow($method, ['POST']);
            $at = $this->optionalPastTime($body, 'ended_at');
            $this->work->applyAutoStop($userId, $at);
            $running = $this->work->runningEntry($userId);
            $this->work->stopTimer($userId, $at);
            $state = $this->timerState($userId);
            $state['stopped'] = $running ? self::entry($this->work->findEntry($userId, (int) $running['id'])) : null;
            return [200, $state];
        }

        if ($route === '/entries') {
            $this->allow($method, ['GET', 'POST']);
            if ($method === 'GET') {
                $from = isset($query['from']) ? self::parseTime($query['from'], 'from') : null;
                $to = isset($query['to']) ? self::parseTime($query['to'], 'to') : null;
                $limit = self::optionalInt($query, 'limit') ?? 100;
                if ($limit < 1 || $limit > 1000) {
                    throw new ApiException(422, 'invalid', 'limit must be between 1 and 1000.');
                }
                $rows = $this->work->listEntries($userId, $from, $to, self::optionalInt($query, 'task_id'), $limit);
                return [200, ['entries' => array_map([self::class, 'entry'], $rows)]];
            }
            $taskId = self::requiredInt($body, 'task_id');
            $id = $this->work->createEntryUtc($userId, $taskId, self::requiredTime($body, 'started_at'), self::requiredTime($body, 'ended_at'));
            return [201, ['entry' => self::entry($this->work->findEntry($userId, $id))]];
        }
        if (preg_match('#^/entries/(\d+)$#', $route, $m)) {
            $this->allow($method, ['GET', 'PATCH', 'DELETE']);
            $id = (int) $m[1];
            $entry = $this->work->findEntry($userId, $id) ?? throw new ApiException(404, 'not_found', 'Entry not found.');
            if ($method === 'PATCH') {
                $taskId = self::optionalInt($body, 'task_id') ?? (int) $entry['task_id'];
                $start = array_key_exists('started_at', $body) ? self::parseTime($body['started_at'], 'started_at') : (int) $entry['started_at_utc'];
                $end = $entry['ended_at_utc'] === null ? null : (int) $entry['ended_at_utc'];
                if (array_key_exists('ended_at', $body)) {
                    if ($body['ended_at'] === null) {
                        throw new ApiException(422, 'invalid', 'ended_at cannot be cleared. Use /timer/start to start a timer.');
                    }
                    $end = self::parseTime($body['ended_at'], 'ended_at');
                }
                $this->work->updateEntryUtc($userId, $id, $taskId, $start, $end);
                $entry = $this->work->findEntry($userId, $id);
            } elseif ($method === 'DELETE') {
                $this->work->deleteEntry($userId, $id);
                return [204, null];
            }
            return [200, ['entry' => self::entry($entry)]];
        }

        if ($route === '/activity') {
            $this->allow($method, ['GET']);
            $timezone = (string) $user['timezone'];
            $period = $query['period'] ?? ReportService::DEFAULT_ACTIVITY_PERIOD;
            $periods = ReportService::activityPeriods($timezone);
            if (!in_array($period, $periods, true)) {
                throw new ApiException(422, 'invalid', 'period must be one of ' . implode(', ', $periods) . '.');
            }
            return [200, ['timezone' => $timezone] + $this->reports->activity(
                $userId,
                $timezone,
                $period,
                self::optionalInt($query, 'category_id'),
                self::optionalInt($query, 'task_id')
            )];
        }

        if ($route === '/reports') {
            $this->allow($method, ['GET']);
            $taskId = self::optionalInt($query, 'task_id');
            $categoryId = self::optionalInt($query, 'category_id');
            $report = $this->reports->report(
                $userId,
                (string) $user['timezone'],
                (string) ($query['range'] ?? '7d'),
                (string) ($query['aggregate'] ?? '24h'),
                (string) ($query['start'] ?? ''),
                $taskId !== null && $taskId > 0 ? $taskId : null,
                categoryId: $categoryId !== null && $categoryId > 0 ? $categoryId : null
            );
            return [200, self::report($report, (string) $user['timezone'])];
        }

        throw new ApiException(404, 'not_found', 'Unknown endpoint.');
    }

    // ---------------------------------------------------------------------
    // Auth
    // ---------------------------------------------------------------------

    private function requestCode(array $body, string $ip, string $userAgent): array
    {
        $purpose = self::purpose($body);
        $name = $purpose === 'register' ? self::string($body, 'name') : null;
        $result = $this->auth->requestOtp($purpose, (string) ($body['email'] ?? ''), $name, $ip, $userAgent);
        if (!$result['ok']) {
            $message = (string) $result['error'];
            $status = match (true) {
                str_starts_with($message, 'Too many'), str_starts_with($message, 'Wait') => 429,
                str_starts_with($message, 'Invalid'), str_starts_with($message, 'Name') => 422,
                default => 503,
            };
            throw new ApiException($status, $status === 429 ? 'rate_limited' : ($status === 422 ? 'invalid' : 'unavailable'), $message);
        }
        // Same answer whether or not the account exists (see AuthService::requestOtp).
        return [202, ['status' => 'sent']];
    }

    private function verifyCode(array $body): array
    {
        $purpose = self::purpose($body);
        $email = (string) ($body['email'] ?? '');
        $result = $this->auth->verifyOtp($purpose, $email, (string) ($body['code'] ?? ''), $purpose === 'register' ? (string) ($body['name'] ?? '') : null);
        if (!$result['ok']) {
            throw new ApiException(401, 'invalid_code', (string) $result['error']);
        }

        $userId = (int) $result['user_id'];
        $deviceName = trim((string) ($body['device_name'] ?? ''));
        $token = $this->tokens->create($userId, $deviceName !== '' ? $deviceName : 'API client');
        return [201, [
            'token' => $token['token'],
            'token_type' => 'Bearer',
            'user' => self::user($this->auth->findUserById($userId)),
        ]];
    }

    /** Checks a token without the side effects of a request, such as auto-stop. */
    public function isValidToken(string $bearer): bool
    {
        return $this->tokens->authenticate($bearer) !== null;
    }

    /**
     * A bearer token wins when one is sent, even an invalid one; the session
     * is only used for requests without an Authorization header.
     *
     * @return array{user: array, token_id: int|null} token_id is null for a browser session
     */
    private function authenticate(?string $bearer, ?int $sessionUserId): array
    {
        if ($bearer !== null && $bearer !== '') {
            $session = $this->tokens->authenticate($bearer);
        } elseif ($sessionUserId !== null) {
            $user = $this->auth->findUserById($sessionUserId);
            $session = $user === null ? null : ['user' => $user, 'token_id' => null];
        } else {
            $session = null;
        }
        if ($session === null) {
            throw new ApiException(401, 'unauthenticated', 'A valid bearer token is required.');
        }
        return $session;
    }

    private function updateMe(array $user, array $body): array
    {
        $timezone = array_key_exists('timezone', $body) ? (string) $body['timezone'] : (string) $user['timezone'];
        if (!in_array($timezone, DateTimeZone::listIdentifiers(), true)) {
            throw new ApiException(422, 'invalid', 'Unknown timezone.');
        }
        $theme = array_key_exists('theme', $body) ? (string) $body['theme'] : (string) $user['theme'];
        if (!in_array($theme, ['system', 'light', 'dark'], true)) {
            throw new ApiException(422, 'invalid', 'theme must be system, light or dark.');
        }
        $name = array_key_exists('name', $body) ? trim((string) $body['name']) : (string) $user['name'];
        if ($name === '') {
            throw new ApiException(422, 'invalid', 'name cannot be empty.');
        }
        $historyRange = array_key_exists('history_range', $body) ? self::range($body['history_range'], 'history_range') : null;
        $autoStop = null;
        if (array_key_exists('auto_stop_minutes', $body)) {
            $value = $body['auto_stop_minutes'];
            $autoStop = is_bool($value) ? false : filter_var($value, FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 0, 'max_range' => PreferenceService::MAX_AUTO_STOP_MINUTES],
            ]);
            if ($autoStop === false) {
                throw new ApiException(422, 'invalid', 'auto_stop_minutes must be a whole number from 0 (off) to ' . PreferenceService::MAX_AUTO_STOP_MINUTES . '.');
            }
        }

        $this->db->pdo()->prepare('UPDATE users SET name = :name, timezone = :timezone, theme = :theme WHERE id = :id')
            ->execute([':name' => $name, ':timezone' => $timezone, ':theme' => $theme, ':id' => $user['id']]);
        if ($historyRange !== null) {
            $this->prefs->setHistoryRange((int) $user['id'], $historyRange);
        }
        if ($autoStop !== null) {
            $this->prefs->setAutoStopMinutes((int) $user['id'], $autoStop);
        }
        return $this->auth->findUserById((int) $user['id']) ?? $user;
    }

    private function timerState(int $userId): array
    {
        $running = $this->work->runningEntry($userId);
        return [
            'running' => $running !== null,
            'entry' => $running ? self::entry($this->work->findEntry($userId, (int) $running['id'])) : null,
            'server_time' => self::time(time()),
        ];
    }

    // ---------------------------------------------------------------------
    // Input helpers
    // ---------------------------------------------------------------------

    private function allow(string $method, array $methods): void
    {
        if (!in_array($method, $methods, true)) {
            throw new ApiException(405, 'method_not_allowed', 'Use ' . implode(', ', $methods) . ' for this endpoint.');
        }
    }

    private static function purpose(array $body): string
    {
        $purpose = (string) ($body['purpose'] ?? 'login');
        if (!in_array($purpose, ['login', 'register'], true)) {
            throw new ApiException(422, 'invalid', 'purpose must be login or register.');
        }
        return $purpose;
    }

    /** ?sort=recent (most recently used first) or ?sort=name (the default). */
    private static function recentFirst(array $query): bool
    {
        $sort = $query['sort'] ?? 'name';
        if ($sort !== 'name' && $sort !== 'recent') {
            throw new ApiException(422, 'invalid', 'sort must be name or recent.');
        }
        return $sort === 'recent';
    }

    /** A range key ("24h", "7d", "30d"), or a 422. */
    private static function range(mixed $value, string $field): string
    {
        if (!is_string($value) || !isset(ReportService::RANGES[$value])) {
            throw new ApiException(422, 'invalid', $field . ' must be one of ' . implode(', ', array_keys(ReportService::RANGES)) . '.');
        }
        return $value;
    }

    private static function string(array $input, string $key): string
    {
        $value = $input[$key] ?? '';
        if (!is_string($value) && !is_int($value)) {
            throw new ApiException(422, 'invalid', $key . ' must be a string.');
        }
        return (string) $value;
    }

    private static function optionalInt(array $input, string $key): ?int
    {
        if (!isset($input[$key]) || $input[$key] === '') {
            return null;
        }
        $value = $input[$key];
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^\d{1,18}$/', $value)) {
            return (int) $value;
        }
        throw new ApiException(422, 'invalid', $key . ' must be an integer.');
    }

    private static function requiredInt(array $input, string $key): int
    {
        return self::optionalInt($input, $key) ?? throw new ApiException(422, 'invalid', $key . ' is required.');
    }

    private static function requiredTime(array $input, string $key): int
    {
        if (!isset($input[$key])) {
            throw new ApiException(422, 'invalid', $key . ' is required.');
        }
        return self::parseTime($input[$key], $key);
    }

    /** An optional timestamp that may not be in the future (offline clients reporting what already happened). */
    private function optionalPastTime(array $input, string $key): ?int
    {
        if (!isset($input[$key])) {
            return null;
        }
        $at = self::parseTime($input[$key], $key);
        $now = time();
        if ($at > $now + self::FUTURE_SKEW_SECONDS) {
            throw new ApiException(422, 'invalid', $key . ' cannot be in the future.');
        }
        return min($at, $now);
    }

    /** Accepts Unix seconds or ISO 8601 with an explicit offset ("Z" or "+02:00"). */
    public static function parseTime(mixed $value, string $field): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value)) {
            if (preg_match('/^\d{1,12}$/', $value)) {
                return (int) $value;
            }
            if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})$/i', $value)) {
                try {
                    return (new DateTimeImmutable($value))->getTimestamp();
                } catch (\Exception) {
                    // Falls through to the error below.
                }
            }
        }
        throw new ApiException(422, 'invalid', $field . ' must be Unix seconds or ISO 8601 with a timezone offset.');
    }

    // ---------------------------------------------------------------------
    // Output shapes
    // ---------------------------------------------------------------------

    private static function error(string $code, string $message): array
    {
        return ['error' => ['code' => $code, 'message' => $message]];
    }

    public static function time(?int $utc): ?string
    {
        return $utc === null ? null : gmdate('Y-m-d\TH:i:s\Z', $utc);
    }

    private static function user(?array $user): ?array
    {
        if ($user === null) {
            return null;
        }
        return [
            'id' => (int) $user['id'],
            'email' => (string) $user['email'],
            'name' => (string) $user['name'],
            'timezone' => (string) $user['timezone'],
            'theme' => (string) $user['theme'],
            'created_at' => self::time((int) $user['created_at_utc']),
        ];
    }

    /**
     * A token without its value or hash; current marks the one making the call.
     * prefix ("hf_" + 6 hex characters, as Settings shows it) helps tell
     * devices apart and is far too short to use as a token.
     */
    private static function token(array $row, ?int $currentId): array
    {
        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'prefix' => (string) $row['prefix'],
            'created_at' => self::time((int) $row['created_at_utc']),
            'last_used_at' => self::time($row['last_used_at_utc'] === null ? null : (int) $row['last_used_at_utc']),
            'current' => $currentId !== null && (int) $row['id'] === $currentId,
        ];
    }

    private static function category(?array $row): ?array
    {
        return $row === null ? null : [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'created_at' => self::time((int) $row['created_at_utc']),
        ];
    }

    private static function task(?array $row): ?array
    {
        return $row === null ? null : [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'category_id' => (int) $row['category_id'],
            'category_name' => (string) $row['category_name'],
            'created_at' => self::time((int) $row['created_at_utc']),
        ];
    }

    private static function entry(?array $row): ?array
    {
        if ($row === null) {
            return null;
        }
        $start = (int) $row['started_at_utc'];
        $end = $row['ended_at_utc'] === null ? null : (int) $row['ended_at_utc'];
        return [
            'id' => (int) $row['id'],
            'task_id' => (int) $row['task_id'],
            'task_name' => (string) $row['task_name'],
            'category_id' => (int) $row['category_id'],
            'category_name' => (string) $row['category_name'],
            'started_at' => self::time($start),
            'ended_at' => self::time($end),
            'running' => $end === null,
            'duration_seconds' => ($end ?? time()) - $start,
            'updated_at' => self::time((int) $row['updated_at_utc']),
        ];
    }

    /** Category > task (> entry) tree from ReportService, with totals. */
    private static function tree(array $tree, bool $withItems): array
    {
        return [
            'total_seconds' => (int) $tree['total_seconds'],
            'categories' => array_map(static fn(array $category): array => [
                'id' => (int) $category['id'],
                'name' => (string) $category['name'],
                'seconds' => (int) $category['seconds'],
                'tasks' => array_map(static fn(array $task): array => [
                    'id' => (int) $task['id'],
                    'name' => (string) $task['name'],
                    'seconds' => (int) $task['seconds'],
                ] + ($withItems ? ['entries' => array_map(static fn(array $item): array => [
                    'id' => (int) $item['id'],
                    'started_at' => self::time((int) $item['started_at_utc']),
                    'ended_at' => self::time($item['ended_at_utc'] === null ? null : (int) $item['ended_at_utc']),
                    'running' => $item['ended_at_utc'] === null,
                    'duration_seconds' => (int) $item['seconds'],
                    'seconds_in_range' => (int) $item['clipped_seconds'],
                ], $task['items'])] : []), $category['tasks']),
            ], $tree['categories']),
        ];
    }

    private static function report(array $report, string $timezone): array
    {
        $local = static fn(DateTimeInterface $dt): string => $dt->format(DATE_ATOM);
        $tree = self::tree(...);

        return [
            'timezone' => $timezone,
            'range' => $report['range'],
            'aggregate' => $report['aggregate'],
            'category_id' => $report['category_id'],
            'task_id' => $report['task_id'],
            'start' => $local($report['start_local']),
            // True when no (valid) start was given and the default was used.
            'start_defaulted' => (bool) $report['start_defaulted'],
            'end' => $local($report['end_local']),
            'overall' => $tree($report['overall'], true),
            'buckets' => array_map(static fn(array $bucket): array => [
                'start' => $local($bucket['start_local']),
                'end' => $local($bucket['end_local']),
            ] + $tree($bucket, false), $report['buckets']),
        ];
    }
}
