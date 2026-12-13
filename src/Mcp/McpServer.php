<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Api\ApiController;

/**
 * Model Context Protocol (MCP) server over Streamable HTTP, mounted at /mcp.
 *
 * Lets AI assistants (Claude, Cursor and other MCP clients) use a Hourflint
 * account through tools such as start_timer and get_report. It is stateless:
 * every POST carries one JSON-RPC 2.0 message (or a batch) and gets a JSON
 * response, with no sessions and no server-initiated streams.
 *
 * Each tool is a thin wrapper around a JSON API call (ApiController), so the
 * API and MCP share validation, auth and behaviour. Authentication is the
 * same bearer token as the API ("Authorization: Bearer hf_...").
 */
final class McpServer
{
    public const SERVER_VERSION = '1.0.0';

    /** Newest first; the first is offered when the client asks for an unknown version. */
    public const PROTOCOL_VERSIONS = ['2025-06-18', '2025-03-26', '2024-11-05'];

    public function __construct(private readonly ApiController $api)
    {
    }

    /**
     * @return array{0: int, 1: array|null, 2: array<string, string>} HTTP status, JSON body (null for 202), extra headers
     */
    public function handle(string $method, string $rawBody, ?string $bearer, string $ip = '', string $userAgent = ''): array
    {
        if ($method !== 'POST') {
            // No server-initiated SSE stream and no sessions to delete.
            return [405, null, ['Allow' => 'POST']];
        }

        $message = json_decode($rawBody, true);
        if (!is_array($message)) {
            return [400, self::error(null, -32700, 'Parse error: the body must be a JSON-RPC message.'), []];
        }

        // Every call needs a token; reply like an HTTP API so clients can prompt for one.
        if ($bearer === null || $bearer === '' || !$this->authenticated($bearer)) {
            return [401, self::error(self::firstId($message), -32001, 'A valid bearer token is required. Create one in Hourflint under Settings → API tokens.'), [
                'WWW-Authenticate' => 'Bearer realm="hourflint", error="invalid_token"',
            ]];
        }

        if (array_is_list($message)) {
            if ($message === []) {
                return [400, self::error(null, -32600, 'Invalid request: empty batch.'), []];
            }
            $responses = [];
            foreach ($message as $item) {
                $response = is_array($item) ? $this->dispatch($item, $bearer, $ip, $userAgent) : self::error(null, -32600, 'Invalid request.');
                if ($response !== null) {
                    $responses[] = $response;
                }
            }
            return $responses === [] ? [202, null, []] : [200, $responses, []];
        }

        $response = $this->dispatch($message, $bearer, $ip, $userAgent);
        return $response === null ? [202, null, []] : [200, $response, []];
    }

    /** One JSON-RPC message; null for notifications and client responses (nothing to send back). */
    private function dispatch(array $message, string $bearer, string $ip, string $userAgent): ?array
    {
        $hasId = array_key_exists('id', $message);
        $id = $message['id'] ?? null;
        $method = $message['method'] ?? null;

        if (($message['jsonrpc'] ?? null) !== '2.0' || ($hasId && !is_string($id) && !is_int($id))) {
            return self::error($hasId ? $id : null, -32600, 'Invalid request.');
        }
        if (!is_string($method)) {
            // A response to something we never send, or garbage: ignore responses, reject the rest.
            return array_key_exists('result', $message) || array_key_exists('error', $message)
                ? null
                : self::error($hasId ? $id : null, -32600, 'Invalid request: method is required.');
        }
        if (!$hasId) {
            return null; // notifications (initialized, cancelled, ...) need no reply
        }

        $params = $message['params'] ?? [];
        if (!is_array($params)) {
            return self::error($id, -32602, 'Invalid params.');
        }

        return match ($method) {
            'initialize' => self::result($id, $this->initialize($params)),
            'ping' => self::result($id, new \stdClass()),
            'tools/list' => self::result($id, ['tools' => self::tools()]),
            'tools/call' => $this->callTool($id, $params, $bearer, $ip, $userAgent),
            'resources/list' => self::result($id, ['resources' => []]),
            'prompts/list' => self::result($id, ['prompts' => []]),
            default => self::error($id, -32601, 'Method not found: ' . $method),
        };
    }

    private function initialize(array $params): array
    {
        $requested = (string) ($params['protocolVersion'] ?? '');
        return [
            'protocolVersion' => in_array($requested, self::PROTOCOL_VERSIONS, true) ? $requested : self::PROTOCOL_VERSIONS[0],
            'capabilities' => ['tools' => ['listChanged' => false]],
            'serverInfo' => ['name' => 'hourflint', 'title' => 'Hourflint', 'version' => self::SERVER_VERSION],
            'instructions' => 'Hourflint is a time tracker. Work is organised as categories that contain tasks; time entries belong to a task. '
                . 'Only one timer runs at a time, and starting a timer for another task stops the running one. '
                . 'Times in results are UTC (ISO 8601 with Z); call get_profile for the user\'s timezone and convert when talking to the user. '
                . 'When passing times, use ISO 8601 with an offset, for example 2026-11-30T09:00:00-05:00. '
                . 'Prefer start_timer with category_name and task_name: tasks are found by name (case-insensitive) or created.',
        ];
    }

    private function authenticated(string $bearer): bool
    {
        [$status] = $this->api->handle('GET', '/api/v1/me', [], [], $bearer);
        return $status === 200;
    }

    // ---------------------------------------------------------------------
    // Tools
    // ---------------------------------------------------------------------

    /** Tool definitions for tools/list. */
    public static function tools(): array
    {
        $time = ['type' => 'string', 'description' => 'ISO 8601 with a timezone offset (e.g. 2026-11-30T09:00:00-05:00 or ...Z).'];
        $readOnly = ['readOnlyHint' => true, 'openWorldHint' => false];
        $write = ['readOnlyHint' => false, 'destructiveHint' => false, 'openWorldHint' => false];

        return [
            self::tool('get_profile', 'Get profile', 'The signed-in user: name, email and timezone. Use the timezone to show times in local time.', [], [], $readOnly),
            self::tool('get_timer', 'Get running timer', 'Whether a timer is running, and for which task, since when.', [], [], $readOnly),
            self::tool('start_timer', 'Start timer', 'Start tracking a task. Pass task_id, or category_name and task_name (found case-insensitively, or created). If another task is running it is stopped first. Optional started_at records an earlier start.', [
                'task_id' => ['type' => 'integer', 'description' => 'An existing task id (from list_tasks).'],
                'category_name' => ['type' => 'string', 'description' => 'Category name, e.g. "Client work".'],
                'task_name' => ['type' => 'string', 'description' => 'Task name, e.g. "Landing page".'],
                'started_at' => array_merge($time, ['description' => 'When work started, if earlier than now. ' . $time['description']]),
            ], [], $write),
            self::tool('stop_timer', 'Stop timer', 'Stop the running timer. Optional ended_at records an earlier stop time.', [
                'ended_at' => array_merge($time, ['description' => 'When work stopped, if earlier than now. ' . $time['description']]),
            ], [], $write + ['idempotentHint' => true]),
            self::tool('list_categories', 'List categories', 'All categories (projects) of the user.', [], [], $readOnly),
            self::tool('list_tasks', 'List tasks', 'Tasks with their category, optionally for one category.', [
                'category_id' => ['type' => 'integer', 'description' => 'Only tasks in this category.'],
            ], [], $readOnly),
            self::tool('create_task', 'Create task', 'Create a task in a category, creating the category if needed. Returns the existing task if the name is already used.', [
                'category_name' => ['type' => 'string'],
                'task_name' => ['type' => 'string'],
            ], ['category_name', 'task_name'], $write + ['idempotentHint' => true]),
            self::tool('list_entries', 'List time entries', 'Time entries, newest first, optionally limited to a time window or a task.', [
                'from' => array_merge($time, ['description' => 'Entries overlapping this time or later. ' . $time['description']]),
                'to' => array_merge($time, ['description' => 'Entries starting before this time. ' . $time['description']]),
                'task_id' => ['type' => 'integer'],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1000, 'description' => 'Default 100.'],
            ], [], $readOnly),
            self::tool('add_entry', 'Add time entry', 'Record completed work after the fact. Pass task_id, or category_name and task_name (found or created).', [
                'task_id' => ['type' => 'integer'],
                'category_name' => ['type' => 'string'],
                'task_name' => ['type' => 'string'],
                'started_at' => $time,
                'ended_at' => $time,
            ], ['started_at', 'ended_at'], $write),
            self::tool('edit_entry', 'Edit time entry', 'Change the task or times of an entry. Only the fields given change.', [
                'entry_id' => ['type' => 'integer'],
                'task_id' => ['type' => 'integer'],
                'started_at' => $time,
                'ended_at' => $time,
            ], ['entry_id'], $write + ['idempotentHint' => true]),
            self::tool('delete_entry', 'Delete time entry', 'Permanently delete a time entry. Confirm with the user first.', [
                'entry_id' => ['type' => 'integer'],
            ], ['entry_id'], ['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => true, 'openWorldHint' => false]),
            self::tool('get_report', 'Get report', 'Tracked time by category and task for a window in the user\'s timezone, split into buckets (e.g. per day).', [
                'range' => ['type' => 'string', 'enum' => ['24h', '7d', '30d'], 'description' => 'Window length. Default 7d.'],
                'aggregate' => ['type' => 'string', 'enum' => ['24h', '7d', '30d'], 'description' => 'Bucket size. Default 24h.'],
                'start' => ['type' => 'string', 'description' => 'Window start in the user\'s local time, YYYY-MM-DDTHH:MM. Default: the window ends today.'],
                'category_id' => ['type' => 'integer', 'description' => 'Only this category.'],
                'task_id' => ['type' => 'integer', 'description' => 'Only this task.'],
            ], [], $readOnly),
        ];
    }

    private function callTool(int|string $id, array $params, string $bearer, string $ip, string $userAgent): array
    {
        $name = $params['name'] ?? null;
        $args = $params['arguments'] ?? [];
        if (!is_string($name) || !in_array($name, array_column(self::tools(), 'name'), true)) {
            return self::error($id, -32602, 'Unknown tool: ' . (is_string($name) ? $name : '(none)'));
        }
        if (!is_array($args)) {
            return self::error($id, -32602, 'Tool arguments must be an object.');
        }

        $call = fn(string $method, string $route, array $body = [], array $query = []): array
            => $this->api->handle($method, '/api/v1' . $route, $query, $body, $bearer, $ip, $userAgent);
        $pick = static fn(array $keys): array => array_intersect_key($args, array_flip($keys));

        [$status, $body] = match ($name) {
            'get_profile' => $call('GET', '/me'),
            'get_timer' => $call('GET', '/timer'),
            'start_timer' => $call('POST', '/timer/start', $pick(['task_id', 'category_name', 'task_name', 'started_at'])),
            'stop_timer' => $call('POST', '/timer/stop', $pick(['ended_at'])),
            'list_categories' => $call('GET', '/categories'),
            'list_tasks' => $call('GET', '/tasks', [], self::query($pick(['category_id']))),
            'create_task' => $call('POST', '/tasks', ['category_name' => $args['category_name'] ?? '', 'name' => $args['task_name'] ?? '']),
            'list_entries' => $call('GET', '/entries', [], self::query($pick(['from', 'to', 'task_id', 'limit']))),
            'add_entry' => $this->addEntry($call, $args),
            'edit_entry' => $call('PATCH', '/entries/' . (int) ($args['entry_id'] ?? 0), $pick(['task_id', 'started_at', 'ended_at'])),
            'delete_entry' => $call('DELETE', '/entries/' . (int) ($args['entry_id'] ?? 0)),
            'get_report' => $call('GET', '/reports', [], self::query($pick(['range', 'aggregate', 'start', 'category_id', 'task_id']))),
        };

        if ($status >= 400) {
            // Tool-level failure: reported in the result so the model can read it and adjust.
            $message = (string) ($body['error']['message'] ?? 'The request failed.');
            return self::result($id, ['content' => [['type' => 'text', 'text' => $message]], 'isError' => true]);
        }

        $structured = $body ?? ['deleted' => true];
        return self::result($id, [
            'content' => [['type' => 'text', 'text' => json_encode($structured, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]],
            'structuredContent' => $structured,
            'isError' => false,
        ]);
    }

    /** add_entry accepts names as well as a task id, like start_timer. */
    private function addEntry(callable $call, array $args): array
    {
        $taskId = $args['task_id'] ?? null;
        if ($taskId === null) {
            [$status, $body] = $call('POST', '/tasks', ['category_name' => $args['category_name'] ?? '', 'name' => $args['task_name'] ?? '']);
            if ($status >= 400) {
                return [$status, $body];
            }
            $taskId = $body['task']['id'];
        }
        return $call('POST', '/entries', [
            'task_id' => $taskId,
            'started_at' => $args['started_at'] ?? null,
            'ended_at' => $args['ended_at'] ?? null,
        ]);
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private static function tool(string $name, string $title, string $description, array $properties, array $required, array $annotations): array
    {
        $schema = ['type' => 'object', 'properties' => $properties === [] ? new \stdClass() : $properties, 'additionalProperties' => false];
        if ($required !== []) {
            $schema['required'] = $required;
        }
        return [
            'name' => $name,
            'title' => $title,
            'description' => $description,
            'inputSchema' => $schema,
            'annotations' => ['title' => $title] + $annotations,
        ];
    }

    /** Query strings are strings; the API parses them as it does for HTTP. */
    private static function query(array $args): array
    {
        return array_map(static fn($value): string => is_bool($value) ? ($value ? '1' : '0') : (string) $value, $args);
    }

    private static function firstId(array $message): int|string|null
    {
        $first = array_is_list($message) ? ($message[0] ?? []) : $message;
        $id = is_array($first) ? ($first['id'] ?? null) : null;
        return is_int($id) || is_string($id) ? $id : null;
    }

    private static function result(int|string $id, array|object $result): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    private static function error(int|string|null $id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }
}
