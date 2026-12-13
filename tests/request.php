<?php

declare(strict_types=1);

/**
 * Serves one request with the real Application and prints the outcome as JSON.
 * Run by testHttpRequests() in a process of its own, because redirects end the
 * script. (The PHP command line keeps the status but not the headers, so a
 * redirect shows up as a 302.) Reads {config, method, path, session, server, post} as JSON on stdin.
 */

spl_autoload_register(static function (string $class): void {
    $path = dirname(__DIR__) . '/src/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (str_starts_with($class, 'App\\') && is_file($path)) {
        require $path;
    }
});

$request = json_decode((string) stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
$root = dirname(__DIR__);
// Only the test's own overrides: never config/local.php or the real database.
$config = App\Config::merge(require $root . '/config/default.php', $request['config']);

$_SERVER = $request['server'] + [
    'REQUEST_METHOD' => $request['method'],
    'REQUEST_URI' => $request['path'],
    'SCRIPT_NAME' => '/index.php',
    'HTTP_HOST' => 'localhost',
    'HTTP_USER_AGENT' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/131.0.0.0 Safari/537.36',
];
$_POST = $request['post'];
$_COOKIE = [];
parse_str((string) parse_url($request['path'], PHP_URL_QUERY), $_GET);
session_id($request['session']);
http_response_code(200);

ob_start();
register_shutdown_function(static function (): void {
    $body = '';
    while (ob_get_level() > 0) {
        $body = ob_get_clean() . $body;
    }
    $sessionId = session_id();
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    echo json_encode(['status' => http_response_code(), 'session' => $sessionId, 'body' => $body], JSON_INVALID_UTF8_SUBSTITUTE);
});

$database = new App\Database($config['db']['path']);
(new App\Application($config, $database, new App\Mail\LogMailer($config['mail']['log_path']), $root))->run();
