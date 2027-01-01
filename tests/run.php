<?php

declare(strict_types=1);

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'App\\')) {
        $path = dirname(__DIR__) . '/src/' . str_replace('\\', '/', substr($class, 4)) . '.php';
        if (is_file($path)) {
            require $path;
        }
    }
});

use App\Database;
use App\Mail\LogMailer;
use App\Services\AuthService;
use App\Services\ReportService;
use App\Services\WorkService;
use App\UrlPath;
use App\Util;

require dirname(__DIR__) . '/public/bootstrap_resolver.php';

function assertTrue(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException('Assertion failed: ' . $message);
    }
}

function assertThrows(callable $fn, string $message): void {
    $thrown = false;
    try {
        $fn();
    } catch (Throwable) {
        $thrown = true;
    }
    assertTrue($thrown, $message);
}

function setupDb(): array {
    $tmp = sys_get_temp_dir() . '/hourflint_test_' . bin2hex(random_bytes(5)) . '.sqlite';
    $db = new Database($tmp);
    $db->migrate(dirname(__DIR__) . '/database/schema.sql');
    return [$db, $tmp];
}

function baseSecurity(): array {
    return [
        'otp_ttl_seconds' => 600,
        'otp_max_attempts' => 3,
        'otp_resend_cooldown_seconds' => 0,
        'otp_email_window_seconds' => 3600,
        'otp_email_max_requests' => 6,
        'otp_ip_window_seconds' => 3600,
        'otp_ip_max_requests' => 50,
        'remember_me_ttl_seconds' => 2592000,
    ];
}

function testDemoLogin(): void {
    [$db, $path] = setupDb();
    $log = sys_get_temp_dir() . '/mail_' . bin2hex(random_bytes(3)) . '.log';
    $now = time();
    $db->pdo()->exec("INSERT INTO users (email,name,timezone,theme,created_at_utc) VALUES ('demo@example.com','Demo','UTC','system',$now)");
    $db->pdo()->exec("INSERT INTO users (email,name,timezone,theme,created_at_utc) VALUES ('other@example.com','Other','UTC','system',$now)");
    $security = array_merge(baseSecurity(), ['demo_login' => ['email' => ' Demo@Example.com ', 'code' => '246810']]);
    $auth = new AuthService($db, new LogMailer($log), $security);

    $req = $auth->requestOtp('login', 'DEMO@example.com', null, '127.0.1.1', 'test');
    assertTrue($req['ok'] === true && !isset($req['code']), 'Demo login request succeeds without returning a code');
    assertTrue(!is_file($log) || !str_contains((string) file_get_contents($log), 'demo@example.com'), 'No email is sent for the demo login');
    assertTrue($auth->verifyOtp('login', 'demo@example.com', '000000')['ok'] === false, 'A wrong code is still rejected');
    $ok = $auth->verifyOtp('login', 'demo@example.com', '246810');
    assertTrue($ok['ok'] === true && (int) $ok['user_id'] === 1, 'The fixed code signs in to the demo account');
    assertTrue($auth->verifyOtp('login', 'demo@example.com', '246810')['ok'] === false, 'The fixed code is single-use per request');

    $other = $auth->requestOtp('login', 'other@example.com', null, '127.0.1.1', 'test');
    assertTrue(isset($other['code']), 'Other accounts still get an emailed code');

    $register = $auth->requestOtp('register', 'demo@example.com', 'Demo', '127.0.1.1', 'test');
    assertTrue($register['ok'] === true && $auth->verifyOtp('register', 'demo@example.com', '246810', 'Demo')['ok'] === false, 'The fixed code only works for login');

    $badConfig = new AuthService($db, new LogMailer($log), array_merge(baseSecurity(), ['demo_login' => ['email' => 'demo@example.com', 'code' => '12ab']]));
    $bad = $badConfig->requestOtp('login', 'demo@example.com', null, '127.0.1.2', 'test');
    assertTrue(isset($bad['code']), 'An invalid fixed code turns the demo login off');

    // Wrong codes add up across requests; past the daily cap the account gets random emailed codes.
    $capped = new AuthService($db, new LogMailer($log), array_merge(baseSecurity(), ['demo_login' => ['email' => 'demo@example.com', 'code' => '246810', 'max_failures_per_day' => 3]]));
    $db->pdo()->exec("DELETE FROM otp_challenges WHERE email = 'demo@example.com'");
    $first = $capped->requestOtp('login', 'demo@example.com', null, '127.0.1.3', 'test');
    assertTrue(!isset($first['code']), 'Under the cap the demo login is on');
    $capped->verifyOtp('login', 'demo@example.com', '000001');
    $capped->verifyOtp('login', 'demo@example.com', '000002');
    $second = $capped->requestOtp('login', 'demo@example.com', null, '127.0.1.3', 'test');
    assertTrue(!isset($second['code']), 'Failures under the cap keep the demo login on');
    $capped->verifyOtp('login', 'demo@example.com', '000003');
    $third = $capped->requestOtp('login', 'demo@example.com', null, '127.0.1.3', 'test');
    assertTrue(isset($third['code']) && $capped->verifyOtp('login', 'demo@example.com', '246810')['ok'] === ($third['code'] === '246810'), 'At the cap the fixed code stops working');

    // With mail not set up, the demo account gets the same error as everyone else.
    $noMail = new class implements \App\Mail\Mailer {
        public function send(string $to, string $subject, string $body): bool { return true; }
        public function configurationError(): ?string { return 'no sender'; }
    };
    $mailOff = new AuthService($db, $noMail, $security);
    assertTrue($mailOff->requestOtp('login', 'demo@example.com', null, '127.0.1.4', 'test')['ok'] === false, 'The demo login reports the mail problem like any other account');

    unlink($path);
    if (is_file($log)) {
        unlink($log);
    }
}

function testOtpAndMail(): void {
    [$db, $path] = setupDb();
    $log = sys_get_temp_dir() . '/mail_' . bin2hex(random_bytes(3)) . '.log';
    $auth = new AuthService($db, new LogMailer($log), baseSecurity());

    $req = $auth->requestOtp('register', 'a@example.com', 'A', '127.0.0.1', 'test');
    assertTrue($req['ok'] === true, 'OTP request should succeed');
    assertTrue(is_file($log), 'Dev log mail should be created');

    $bad = $auth->verifyOtp('register', 'a@example.com', '000000', 'A');
    assertTrue($bad['ok'] === false, 'Bad OTP must fail');

    $ok = $auth->verifyOtp('register', 'a@example.com', (string) $req['code'], 'A');
    assertTrue($ok['ok'] === true, 'Good OTP must pass');

    $replay = $auth->verifyOtp('register', 'a@example.com', (string) $req['code'], 'A');
    assertTrue($replay['ok'] === false, 'OTP replay must fail after single use');

    unlink($path);
    unlink($log);
}

function testOtpExpiryAndMaxAttempts(): void {
    [$db, $path] = setupDb();
    $log = sys_get_temp_dir() . '/mail_' . bin2hex(random_bytes(3)) . '.log';
    $auth = new AuthService($db, new LogMailer($log), baseSecurity());

    $req = $auth->requestOtp('register', 'expire@example.com', 'Expire', '127.0.0.2', 'test');
    assertTrue($req['ok'] === true, 'OTP request for expiry test should succeed');

    $db->pdo()->exec('UPDATE otp_challenges SET expires_at_utc = ' . (time() - 1) . " WHERE email = 'expire@example.com'");
    $expired = $auth->verifyOtp('register', 'expire@example.com', (string) $req['code'], 'Expire');
    assertTrue($expired['ok'] === false, 'Expired OTP must fail');

    $maxReq = $auth->requestOtp('register', 'attempts@example.com', 'Attempts', '127.0.0.3', 'test');
    assertTrue($maxReq['ok'] === true, 'OTP request for attempt lockout should succeed');

    $auth->verifyOtp('register', 'attempts@example.com', '000000', 'Attempts');
    $auth->verifyOtp('register', 'attempts@example.com', '000000', 'Attempts');
    $auth->verifyOtp('register', 'attempts@example.com', '000000', 'Attempts');

    $afterLockout = $auth->verifyOtp('register', 'attempts@example.com', (string) $maxReq['code'], 'Attempts');
    assertTrue($afterLockout['ok'] === false, 'OTP should be unusable after max-attempt lockout');

    unlink($path);
    unlink($log);
}

function testOtpThrottleAndLoginFlow(): void {
    [$db, $path] = setupDb();
    $log = sys_get_temp_dir() . '/mail_' . bin2hex(random_bytes(3)) . '.log';
    $pdo = $db->pdo();
    $now = time();
    $pdo->exec("INSERT INTO users (email,name,timezone,theme,created_at_utc) VALUES ('login@example.com','Login','UTC','system',$now)");

    $cooldownSecurity = array_merge(baseSecurity(), [
        'otp_resend_cooldown_seconds' => 120,
    ]);
    $cooldownAuth = new AuthService($db, new LogMailer($log), $cooldownSecurity);
    $loginReq = $cooldownAuth->requestOtp('login', 'login@example.com', null, '127.0.0.4', 'test');
    assertTrue($loginReq['ok'] === true, 'Login OTP request should succeed for existing user');
    $cooldownReq = $cooldownAuth->requestOtp('login', 'login@example.com', null, '127.0.0.4', 'test');
    assertTrue($cooldownReq['ok'] === false, 'Immediate resend should be throttled by cooldown');

    $loginOk = $cooldownAuth->verifyOtp('login', 'login@example.com', (string) $loginReq['code']);
    assertTrue($loginOk['ok'] === true && (int) $loginOk['user_id'] === 1, 'Login OTP verification should return existing user');

    // Unknown account: indistinguishable from success, but no usable code exists.
    $logBefore = is_file($log) ? (string) file_get_contents($log) : '';
    $unknownLogin = $cooldownAuth->requestOtp('login', 'missing@example.com', null, '127.0.0.5', 'test');
    assertTrue($unknownLogin['ok'] === true && !isset($unknownLogin['code']), 'Unknown login must look like a normal send without exposing a code');
    assertTrue(!str_contains((string) @file_get_contents($log), 'missing@example.com') && $logBefore === (string) @file_get_contents($log), 'No email may be sent for an unknown login');
    $unknownVerify = $cooldownAuth->verifyOtp('login', 'missing@example.com', '123456');
    assertTrue($unknownVerify['ok'] === false, 'Unknown login can never be verified');

    [$dbThrottle, $pathThrottle] = setupDb();
    $throttleLog = sys_get_temp_dir() . '/mail_' . bin2hex(random_bytes(3)) . '.log';
    $throttleAuth = new AuthService($dbThrottle, new LogMailer($throttleLog), array_merge(baseSecurity(), [
        'otp_email_window_seconds' => 3600,
        'otp_email_max_requests' => 2,
        'otp_ip_window_seconds' => 3600,
        'otp_ip_max_requests' => 2,
        'otp_resend_cooldown_seconds' => 0,
    ]));

    $throttleAuth->requestOtp('register', 'rate@example.com', 'Rate', '127.0.0.6', 'test');
    $throttleAuth->requestOtp('register', 'rate@example.com', 'Rate', '127.0.0.6', 'test');
    $emailLimited = $throttleAuth->requestOtp('register', 'rate@example.com', 'Rate', '127.0.0.6', 'test');
    assertTrue($emailLimited['ok'] === false, 'Per-email throttle should reject excess OTP requests');

    $throttleAuth->requestOtp('register', 'ip1@example.com', 'IP1', '127.0.0.7', 'test');
    $throttleAuth->requestOtp('register', 'ip2@example.com', 'IP2', '127.0.0.7', 'test');
    $ipLimited = $throttleAuth->requestOtp('register', 'ip3@example.com', 'IP3', '127.0.0.7', 'test');
    assertTrue($ipLimited['ok'] === false, 'Per-IP throttle should reject excess OTP requests');

    unlink($path);
    unlink($log);
    unlink($pathThrottle);
    unlink($throttleLog);
}

function testOwnershipCascadeAndTimerIndex(): void {
    [$db, $path] = setupDb();
    $pdo = $db->pdo();
    $now = time();
    $pdo->exec("INSERT INTO users (email,name,timezone,theme,created_at_utc) VALUES ('u1@test','U1','UTC','system',$now),('u2@test','U2','UTC','system',$now)");
    $pdo->exec("INSERT INTO categories (user_id,name,created_at_utc) VALUES (1,'C1',$now),(2,'C2',$now)");
    $pdo->exec("INSERT INTO tasks (user_id,category_id,name,created_at_utc) VALUES (1,1,'T1',$now),(2,2,'T2',$now)");

    $work = new WorkService($db);
    $work->startTimer(1, 1);
    $failed = false;
    try { $work->startTimer(1, 1); } catch (Throwable) { $failed = true; }
    assertTrue($failed, 'Second running timer must fail');

    $failedOwnership = false;
    try { $work->createTask(1, 2, 'Bad link'); } catch (Throwable) { $failedOwnership = true; }
    assertTrue($failedOwnership, 'Cross-user task/category link should fail via composite FK');

    sleep(1);
    $work->stopTimer(1);
    assertThrows(static fn() => $work->deleteCategory(1, 1), 'Category delete must be blocked while it has time entries');
    assertThrows(static fn() => $work->deleteTask(1, 1), 'Task delete must be blocked while it has time entries');

    $pdo->exec('DELETE FROM categories WHERE id = 1');
    $count = (int) $pdo->query('SELECT COUNT(*) FROM time_entries WHERE user_id = 1')->fetchColumn();
    assertTrue($count === 0, 'FK cascade should still remove entries at the DB level');

    unlink($path);
}

function testReportClipping(): void {
    [$db, $path] = setupDb();
    $pdo = $db->pdo();
    $now = time();
    $pdo->exec("INSERT INTO users (email,name,timezone,theme,created_at_utc) VALUES ('dst@test','DST','America/New_York','system',$now)");
    $pdo->exec("INSERT INTO categories (user_id,name,created_at_utc) VALUES (1,'Build',$now)");
    $pdo->exec("INSERT INTO tasks (user_id,category_id,name,created_at_utc) VALUES (1,1,'Code',$now)");

    $start = (new DateTimeImmutable('2026-03-08 01:30:00', new DateTimeZone('America/New_York')))->setTimezone(new DateTimeZone('UTC'))->getTimestamp();
    $end = (new DateTimeImmutable('2026-03-08 03:30:00', new DateTimeZone('America/New_York')))->setTimezone(new DateTimeZone('UTC'))->getTimestamp();
    $pdo->exec("INSERT INTO time_entries (user_id,task_id,started_at_utc,ended_at_utc,created_at_utc,updated_at_utc) VALUES (1,1,$start,$end,$now,$now)");

    $reports = new ReportService($db);
    $week = $reports->report(1, 'America/New_York', '7d', '24h', '2026-03-07T00:00', null, $end + 10);
    assertTrue($week['overall']['total_seconds'] === 3600, 'DST 7d report should count the real 1h of the entry');
    assertTrue(count($week['buckets']) === 7, '7d range aggregated by 24h should yield 7 buckets');
    assertTrue($week['buckets'][1]['total_seconds'] === 3600, 'DST day bucket should hold the entry');
    assertTrue($week['buckets'][1]['end_local']->getTimestamp() - $week['buckets'][1]['start_local']->getTimestamp() === 23 * 3600, 'DST day bucket should be a 23h calendar day');

    $bucketSum = array_sum(array_map(static fn(array $b): int => $b['total_seconds'], $week['buckets']));
    assertTrue($bucketSum === $week['overall']['total_seconds'], 'Bucket totals should add up to the whole-range total');

    $straddle = $reports->report(1, 'America/New_York', '7d', '24h', '2026-03-08T02:00', null, $end + 10);
    assertTrue($straddle['start_defaulted'] === true, 'Non-existent local time (DST gap) should not be accepted as a start');
    $overflow = $reports->report(1, 'America/New_York', '7d', '24h', '2026-02-31T25:70', null, $end + 10);
    assertTrue($overflow['start_defaulted'] === true, 'Overflowing start date/time should fall back to the default start');

    $clipped = $reports->report(1, 'America/New_York', '24h', '24h', '2026-03-08T03:00', null, $end + 10);
    assertTrue($clipped['overall']['total_seconds'] === 1800, 'Report should clip entries to the window start');
    $tree = $clipped['overall']['categories'];
    assertTrue(count($tree) === 1 && $tree[0]['tasks'][0]['name'] === 'Code' && count($tree[0]['tasks'][0]['items']) === 1, 'Report tree should be category > task > entry');
    $item = $tree[0]['tasks'][0]['items'][0];
    assertTrue($item['clipped_seconds'] === 1800 && $item['seconds'] === 3600, 'Items should carry both clipped and full durations');

    $clamped = $reports->report(1, 'America/New_York', '24h', '30d', '2026-03-08T03:00', null, $end + 10);
    assertTrue($clamped['aggregate'] === '24h' && count($clamped['buckets']) === 1, 'Aggregate larger than range should clamp to the range');

    $pdo->exec("INSERT INTO tasks (user_id,category_id,name,created_at_utc) VALUES (1,1,'Review',$now)");
    $pdo->exec('INSERT INTO time_entries (user_id,task_id,started_at_utc,ended_at_utc,created_at_utc,updated_at_utc) VALUES (1,2,' . ($start - 600) . ',' . $start . ",$now,$now)");
    $filtered = $reports->report(1, 'America/New_York', '7d', '7d', '2026-03-07T00:00', 2, $end + 10);
    assertTrue($filtered['overall']['total_seconds'] === 600, 'Task filter should restrict report to that task');

    $defaulted = $reports->report(1, 'America/New_York', '7d', '24h', '', null, $end + 10);
    assertTrue($defaulted['start_defaulted'] === true && $defaulted['start_local']->format('H:i') === '00:00', 'Missing start should default to local midnight');
    assertTrue($defaulted['end_local']->format('Y-m-d') === '2026-03-09', '7d default window should end at the end of today');

    $pdo->exec("INSERT INTO categories (user_id,name,created_at_utc) VALUES (1,'Other',$now)");
    $byCategory = static fn(int $id): int => $reports->report(1, 'America/New_York', '7d', '7d', '2026-03-07T00:00', null, $end + 10, $id)['overall']['total_seconds'];
    assertTrue($byCategory(1) === 4200 && $byCategory(2) === 0, 'Category filter should restrict report to that category');

    $history = $reports->history(1, '24h', $end + 60);
    assertTrue($history['total_seconds'] === 3600 + 600, 'History should aggregate completed entries in the rolling window');
    $pdo->exec("INSERT INTO time_entries (user_id,task_id,started_at_utc,ended_at_utc,created_at_utc,updated_at_utc) VALUES (1,1,$end,NULL,$now,$now)");
    $historyRunning = $reports->history(1, '24h', $end + 60);
    assertTrue($historyRunning['total_seconds'] === 3600 + 600, 'History should exclude the running timer');
    assertTrue(ReportService::normalizeRange('bogus') === '24h', 'Unknown history ranges should fall back to 24h');

    unlink($path);
}

function testManualEntryValidation(): void {
    [$db, $path] = setupDb();
    $pdo = $db->pdo();
    $now = time();
    $pdo->exec("INSERT INTO users (email,name,timezone,theme,created_at_utc) VALUES ('manual@test','Manual','UTC','system',$now)");
    $pdo->exec("INSERT INTO categories (user_id,name,created_at_utc) VALUES (1,'Ops',$now)");
    $pdo->exec("INSERT INTO tasks (user_id,category_id,name,created_at_utc) VALUES (1,1,'Fix',$now)");

    $work = new WorkService($db);

    assertThrows(
        static fn() => $work->createManualEntry(1, 1, '2026-01-01T10:00', '2026-01-01T09:00', 'UTC'),
        'Manual entry should reject end <= start'
    );

    assertThrows(
        static fn() => $work->createManualEntry(1, 1, 'not-a-date', '2026-01-01T11:00', 'UTC'),
        'Manual entry should reject invalid start date-time'
    );

    $work->createManualEntry(1, 1, '2026-01-01T10:00', '2026-01-01T11:00', 'UTC');
    $entryId = (int) $pdo->query('SELECT id FROM time_entries WHERE user_id = 1 ORDER BY id DESC LIMIT 1')->fetchColumn();

    assertThrows(
        static fn() => $work->updateEntry(1, $entryId, '2026-01-01T12:00', '2026-01-01T11:00', 'UTC'),
        'Entry update should reject invalid manual ranges'
    );

    unlink($path);
}

function testNoCaseUniquenessAndResolveOrCreateStart(): void {
    [$db, $path] = setupDb();
    $pdo = $db->pdo();
    $now = time();
    $pdo->exec("INSERT INTO users (email,name,timezone,theme,created_at_utc) VALUES ('compose@test','Composer','UTC','system',$now)");

    $work = new WorkService($db);
    $work->createCategory(1, 'Build');
    assertThrows(
        static fn() => $work->createCategory(1, 'build'),
        'Category NOCASE uniqueness should reject duplicate names'
    );

    $work->createTask(1, 1, 'Code');
    assertThrows(
        static fn() => $work->createTask(1, 1, 'code'),
        'Task NOCASE uniqueness should reject duplicates in same category'
    );

    $work->resolveOrCreateAndStartTimer(1, 'Build', 'Code', 1, 1);
    $running = $work->runningEntry(1);
    assertTrue($running !== null && (int) $running['task_id'] === 1, 'Resolve/start should accept selected IDs that match names');
    $work->stopTimer(1);

    $work->resolveOrCreateAndStartTimer(1, 'Build', 'Deploy', 1, null);
    $runningNewTask = $work->runningEntry(1);
    assertTrue($runningNewTask !== null && strcasecmp((string) $runningNewTask['task_name'], 'Deploy') === 0, 'Resolve/start should create missing task only on Start');
    $work->stopTimer(1);

    $work->resolveOrCreateAndStartTimer(1, 'Ops', 'Review', null, null);
    $runningNewCategory = $work->runningEntry(1);
    assertTrue($runningNewCategory !== null && strcasecmp((string) $runningNewCategory['category_name'], 'Ops') === 0, 'Resolve/start should create missing category and task atomically');
    $work->stopTimer(1);

    assertThrows(
        static fn() => $work->resolveOrCreateAndStartTimer(1, '', 'Review', null, null),
        'Ambiguous typed task without selected category should be rejected by requiring category'
    );

    unlink($path);
}

function testCategoryScopedDuplicateTaskNames(): void {
    [$db, $path] = setupDb();
    $pdo = $db->pdo();
    $now = time();
    $pdo->exec("INSERT INTO users (email,name,timezone,theme,created_at_utc) VALUES ('scoped@test','Scoped','UTC','system',$now)");

    $work = new WorkService($db);
    $work->createCategory(1, 'Client A');
    $work->createCategory(1, 'Client B');
    $work->createTask(1, 1, 'Standup');
    $work->createTask(1, 2, 'Standup');

    $work->resolveOrCreateAndStartTimer(1, 'Client B', 'Standup', null, null);
    $running = $work->runningEntry(1);
    assertTrue($running !== null && strcasecmp((string) $running['category_name'], 'Client B') === 0, 'Category-scoped duplicate task names should resolve within selected category only');

    $work->stopTimer(1);
    unlink($path);
}

function testLocalTimeDisplayHelpers(): void {
    $utc = (new DateTimeImmutable('2026-07-10 18:19:00', new DateTimeZone('UTC')))->getTimestamp();
    $time = Util::utcToLocalTime($utc, 'UTC');
    $full = Util::utcToLocalDateTime($utc, 'UTC');

    assertTrue($time === '06:19 PM', 'Visible time helper should output 12-hour clock');
    assertTrue($full === '2026-07-10 06:19 PM', 'Full datetime helper should include date and local time');
}

function testUrlBasePathHelpers(): void {
    assertTrue(UrlPath::basePathFromScript('/index.php') === '', 'Root index.php should resolve empty base path');
    assertTrue(UrlPath::basePathFromScript('/hourflint/index.php') === '/hourflint', 'Nested index.php should resolve mount base path');
    assertTrue(UrlPath::basePathFromScript('https://example.com/hourflint/index.php') === '/hourflint', 'Absolute script URL should resolve mount base path');

    assertTrue(UrlPath::resolveBasePath(['SCRIPT_NAME' => '/hourflint/index.php'], '') === '/hourflint', 'Runtime script mount should drive base path when APP_BASE_URL is empty');
    assertTrue(UrlPath::resolveBasePath(['SCRIPT_NAME' => '/index.php'], 'https://example.com/hourflint/') === '/hourflint', 'APP_BASE_URL path should override runtime base path when set');
    assertTrue(UrlPath::resolveBasePath(['SCRIPT_NAME' => '/hourflint/index.php'], 'https://example.com/') === '', 'APP_BASE_URL root path should override runtime base path');

    assertTrue(UrlPath::stripBasePath('/hourflint/reports', '/hourflint') === '/reports', 'Base path should be stripped before routing');
    assertTrue(UrlPath::stripBasePath('/hourflint', '/hourflint') === '/', 'Mount path itself should map to app root route');
    assertTrue(UrlPath::stripBasePath('/reports', '/hourflint') === '/reports', 'Non-prefixed request path should remain unchanged');

    assertTrue(UrlPath::appPath('/', '') === '/', 'Root app URL should remain root without base path');
    assertTrue(UrlPath::appPath('/reports', '/hourflint') === '/hourflint/reports', 'App URL should include mount base path');
    assertTrue(UrlPath::appPath('/', '/hourflint') === '/hourflint/', 'App root URL should include trailing slash when mounted');
}

function testAppRootResolver(): void {
    $publicDir = '/tmp/site/public';

    assertTrue(
        hourflintResolveAppRoot([], $publicDir) === '/tmp/site',
        'Default app-root should resolve to parent of public directory'
    );

    assertTrue(
        hourflintResolveAppRoot(['HOURFLINT_ROOT' => '/home/cpanel-user/private-app'], $publicDir) === '/home/cpanel-user/private-app',
        'Server-provided HOURFLINT_ROOT should override default app-root'
    );

    assertTrue(
        hourflintResolveAppRoot(['SPRINTASK_ROOT' => '/home/cpanel-user/legacy-app'], $publicDir) === '/home/cpanel-user/legacy-app',
        'Legacy SPRINTASK_ROOT should still be honoured after the rename'
    );

    assertTrue(
        hourflintResolveAppRoot(['HOURFLINT_ROOT' => '/new', 'SPRINTASK_ROOT' => '/old'], $publicDir) === '/new',
        'HOURFLINT_ROOT should take precedence over legacy SPRINTASK_ROOT'
    );

    assertTrue(
        hourflintResolveBootstrapPath(['HOURFLINT_ROOT' => '/home/cpanel-user/private-app/'], $publicDir) === '/home/cpanel-user/private-app/src/bootstrap.php',
        'Bootstrap path should normalize trailing slashes in configured app-root'
    );

    assertThrows(
        static fn() => hourflintRequireBootstrapPath('/definitely/missing/src/bootstrap.php'),
        'Resolver should throw a clear error when bootstrap path is missing'
    );
}

function renderDashboardTemplateForTest(array $data): string {
    $templatePath = dirname(__DIR__) . '/templates/dashboard.php';
    $defaults = [
        'user' => ['name' => 'Tester', 'timezone' => 'UTC'],
        'composer' => ['categories' => [], 'tasks' => []],
        'categories' => [],
        'history' => ['range' => '7d', 'categories' => [], 'total_seconds' => 0],
        'activity' => ['period' => 'last', 'periods' => ['2025', 'last'], 'total_seconds' => 3600, 'active_days' => 1, 'days' => [['date' => '2026-01-01', 'seconds' => 3600, 'level' => 4]]],
        'running' => null,
        'csrf_token' => 'test-csrf',
        'url' => static fn(string $path = '/'): string => $path,
        'asset' => static fn(string $path): string => $path,
    ];

    extract(array_merge($defaults, $data), EXTR_SKIP);

    ob_start();
    require $templatePath;
    return (string) ob_get_clean();
}

function testDashboardTimerBaselineRendering(): void {
    $html = renderDashboardTemplateForTest([
        'server_now_utc' => 1_090,
        'running' => [
            'started_at_utc' => 1_000,
            'category_name' => 'Build',
            'task_name' => 'Code',
        ],
    ]);
    assertTrue(str_contains($html, 'data-elapsed-baseline="90"'), 'Dashboard should render server-derived elapsed baseline for running timer');
    assertTrue(str_contains($html, 'data-level="4" style="grid-area:6 / 1" title="Thu 01 Jan 2026: 1h 00m"'), 'Activity map should place each day by weekday and name its time');

    $futureStartHtml = renderDashboardTemplateForTest([
        'server_now_utc' => 1_000,
        'running' => [
            'started_at_utc' => 1_100,
            'category_name' => 'Build',
            'task_name' => 'Code',
        ],
    ]);
    assertTrue(str_contains($futureStartHtml, 'data-elapsed-baseline="0"'), 'Dashboard baseline should clamp negative elapsed time to zero');
}

function testRememberMeTokenLifecycle(): void {
    [$db, $path] = setupDb();
    $log = sys_get_temp_dir() . '/mail_' . bin2hex(random_bytes(3)) . '.log';
    $auth = new AuthService($db, new LogMailer($log), baseSecurity());
    $pdo = $db->pdo();
    $now = time();
    $pdo->exec("INSERT INTO users (email,name,timezone,theme,created_at_utc) VALUES ('remember@test','Remember','UTC','system',$now)");
    $userId = 1;

    $login = $auth->completeLogin($userId, true, false, '127.0.0.1', 'test-agent');
    assertTrue($login['remember'] !== null, 'Remember-me should issue a token when requested');
    $cookie = $login['remember']['selector'] . ':' . $login['remember']['validator'];

    $resolved = $auth->loginFromRememberToken($cookie);
    assertTrue($resolved !== null && $resolved['user_id'] === $userId, 'Valid remember cookie should resolve to the user');

    $reused = $auth->loginFromRememberToken($cookie);
    assertTrue($reused === null, 'Rotated remember token must reject the previous cookie value (single use)');

    $login2 = $auth->completeLogin($userId, true, false, '127.0.0.1', 'test-agent');
    $selector2 = $login2['remember']['selector'];
    $tampered = $selector2 . ':deadbeefdeadbeefdeadbeefdeadbeefdeadbeef';
    $badResult = $auth->loginFromRememberToken($tampered);
    assertTrue($badResult === null, 'Tampered validator must be rejected');

    $afterTamper = $auth->loginFromRememberToken($selector2 . ':' . $login2['remember']['validator']);
    assertTrue($afterTamper === null, 'Token must be revoked after a failed validator attempt');

    unlink($path);
    if (is_file($log)) {
        unlink($log);
    }
}

function testLogoutOtherDevicesInvalidatesTokensAndVersion(): void {
    [$db, $path] = setupDb();
    $log = sys_get_temp_dir() . '/mail_' . bin2hex(random_bytes(3)) . '.log';
    $auth = new AuthService($db, new LogMailer($log), baseSecurity());
    $pdo = $db->pdo();
    $now = time();
    $pdo->exec("INSERT INTO users (email,name,timezone,theme,created_at_utc) VALUES ('multidevice@test','Multi','UTC','system',$now)");
    $userId = 1;

    $deviceA = $auth->completeLogin($userId, true, false, '127.0.0.1', 'device-a');
    $deviceACookie = $deviceA['remember']['selector'] . ':' . $deviceA['remember']['validator'];
    $versionA = $deviceA['session_version'];

    $deviceB = $auth->completeLogin($userId, true, true, '127.0.0.2', 'device-b');
    assertTrue($deviceB['session_version'] === $versionA + 1, 'Logging out other devices should bump the session version');

    $staleFromA = $auth->loginFromRememberToken($deviceACookie);
    assertTrue($staleFromA === null, 'Device A remember token should be invalidated by device B logging out other devices');

    assertTrue($auth->sessionVersion($userId) === $versionA + 1, 'sessionVersion() should reflect the bump');

    $deviceBCookie = $deviceB['remember']['selector'] . ':' . $deviceB['remember']['validator'];
    $stillWorks = $auth->loginFromRememberToken($deviceBCookie);
    assertTrue($stillWorks !== null, 'The device performing logout-other-devices should keep its own new session valid');

    unlink($path);
    if (is_file($log)) {
        unlink($log);
    }
}

function testRememberTokenExpiry(): void {
    [$db, $path] = setupDb();
    $log = sys_get_temp_dir() . '/mail_' . bin2hex(random_bytes(3)) . '.log';
    $auth = new AuthService($db, new LogMailer($log), baseSecurity());
    $pdo = $db->pdo();
    $now = time();
    $pdo->exec("INSERT INTO users (email,name,timezone,theme,created_at_utc) VALUES ('expiretoken@test','ExpireToken','UTC','system',$now)");
    $userId = 1;

    $login = $auth->completeLogin($userId, true, false, '127.0.0.1', 'test');
    $pdo->exec('UPDATE remember_tokens SET expires_at_utc = ' . ($now - 1) . " WHERE user_id = $userId");
    $cookie = $login['remember']['selector'] . ':' . $login['remember']['validator'];

    $result = $auth->loginFromRememberToken($cookie);
    assertTrue($result === null, 'Expired remember token must be rejected');

    unlink($path);
    if (is_file($log)) {
        unlink($log);
    }
}

function testDashboardHistoryTreeRendering(): void {
    $html = renderDashboardTemplateForTest([
        'server_now_utc' => 10_000,
        'history' => [
            'range' => '24h',
            'total_seconds' => 3600,
            'categories' => [[
                'id' => 1,
                'name' => 'Build <x>',
                'seconds' => 3600,
                'tasks' => [[
                    'id' => 7,
                    'name' => 'Code',
                    'seconds' => 3600,
                    'items' => [[
                        'id' => 42,
                        'started_at_utc' => 1_000,
                        'ended_at_utc' => 8_200,
                        'seconds' => 7200,
                        'clipped_seconds' => 3600,
                    ]],
                ]],
            ]],
        ],
    ]);
    assertTrue(str_contains($html, '<details class="tree-node tree-category" data-category-id="1" open>'), 'Categories should render expanded by default');
    assertTrue(str_contains($html, '<details class="tree-node tree-task" data-task-id="7">'), 'Tasks should render collapsed by default');
    assertTrue(str_contains($html, '<li class="tree-item" id="entry-42" data-ended-at="8200">'), 'Entries carry their end time for dashboard.js trims');
    assertTrue(str_contains($html, 'Build &lt;x&gt;'), 'Tree labels must be escaped');
    assertTrue(str_contains($html, 'id="entry-detail-42"') && str_contains($html, 'name="range" value="24h"'), 'Entries should render edit forms that keep the range');
    assertTrue(str_contains($html, 'aria-current="page">24h<'), 'Active range filter should be marked');
    assertTrue(str_contains($html, '01h 00m 00s <small class="tree-partial"') && str_contains($html, 'of 2h 00m'), 'Entries straddling the range should show the counted part and their full length');
    assertTrue(str_contains($html, 'form="resume-task-7"') && str_contains($html, 'id="resume-task-7"'), 'Task rows should render a Resume button wired to its form');
    assertTrue(str_contains($html, 'name="range" value="24h"'), 'Manual entry and entry forms should carry the history range');
}

function testViewStatePaths(): void {
    assertTrue(\App\ViewState::historyPath('24h') === '/?range=24h', 'Every valid history range is spelled out (the bare path shows the saved one)');
    assertTrue(\App\ViewState::historyPath('30d') === '/?range=30d', 'Non-default history range should be kept');
    assertTrue(\App\ViewState::historyPath('7d', 'entry-5') === '/?range=7d#entry-5', 'Fragment is appended');
    assertTrue(\App\ViewState::historyPath(null) === '/', 'Missing range gives the bare path');
    assertTrue(\App\ViewState::historyPath('evil') === '/', 'Unknown range should fall back to the default path');
    assertTrue(\App\ViewState::settingsPath(['sort' => 'category', 'dir' => 'asc', 'per' => '10', 'page' => '1']) === '/settings', 'Default grid state should have no query');
    assertTrue(\App\ViewState::settingsPath(['grid_sort' => 'task', 'grid_dir' => 'desc', 'grid_per' => '50', 'grid_page' => '3'], 'grid_') === '/settings?sort=task&dir=desc&per=50&page=3', 'Posted grid state should round-trip');
    assertTrue(\App\ViewState::settingsPath(['sort' => 'x', 'per' => '7', 'page' => '-2']) === '/settings', 'Invalid grid state should be dropped');
}

function testSettingsGridRowsAndRename(): void {
    [$db, $path] = setupDb();
    $pdo = $db->pdo();
    $now = time();
    $pdo->exec("INSERT INTO users (email,name,timezone,theme,created_at_utc) VALUES ('grid@test','Grid','UTC','system',$now),('other@test','O','UTC','system',$now)");
    $pdo->exec("INSERT INTO categories (user_id,name,created_at_utc) VALUES (1,'beta',$now),(1,'Alpha',$now),(1,'Empty',$now),(2,'Theirs',$now)");
    $pdo->exec("INSERT INTO tasks (user_id,category_id,name,created_at_utc) VALUES (1,1,'zeta',$now),(1,1,'Eta',$now),(1,2,'Mu',$now),(2,4,'X',$now)");
    $pdo->exec("INSERT INTO time_entries (user_id,task_id,started_at_utc,ended_at_utc,created_at_utc,updated_at_utc) VALUES (1,3,100,200,$now,$now)");

    $work = new WorkService($db);
    $grid = $work->settingsRows(1);
    $labels = array_map(static fn(array $r): string => $r['category_name'] . '/' . ($r['task_name'] ?? '-'), $grid['rows']);
    assertTrue($labels === ['Alpha/Mu', 'beta/Eta', 'beta/zeta', 'Empty/-'], 'Grid should list task rows plus empty categories, sorted case-insensitively');
    assertTrue((int) $grid['rows'][0]['entry_count'] === 1, 'Grid rows should carry entry counts');

    $byTaskDesc = $work->settingsRows(1, 'task', 'desc');
    assertTrue($byTaskDesc['rows'][0]['task_name'] === 'zeta', 'Grid should sort by task descending');

    $paged = $work->settingsRows(1, 'category', 'asc', 9, 10);
    assertTrue($paged['page'] === 1 && $paged['pages'] === 1 && $paged['per_page'] === 10, 'Out-of-range page should clamp');
    assertTrue($work->settingsRows(1, 'category', 'asc', 1, 7)['per_page'] === 10, 'Unsupported page size should fall back to 10');

    $work->updateCategoryAndTask(1, 1, 'Beta Renamed', 2, 'Eta 2');
    $names = $pdo->query("SELECT c.name || '/' || t.name FROM tasks t JOIN categories c ON c.id = t.category_id WHERE t.user_id = 1 AND c.id = 1 ORDER BY t.id")->fetchAll(PDO::FETCH_COLUMN);
    assertTrue($names === ['Beta Renamed/zeta', 'Beta Renamed/Eta 2'], 'Renaming a category from one row should apply to every row of that category');

    assertThrows(static fn() => $work->updateCategoryAndTask(1, 1, 'alpha', 1, 'zeta'), 'Renaming onto an existing category name should fail');
    assertTrue($pdo->query('SELECT name FROM categories WHERE id = 1')->fetchColumn() === 'Beta Renamed', 'Failed row edit should roll back');
    assertThrows(static fn() => $work->updateCategoryAndTask(1, 2, 'Alpha', 1, 'hijack'), 'Task must belong to the edited category');
    assertThrows(static fn() => $work->updateCategoryAndTask(1, 4, 'Mine', null, null), 'Cannot edit another user\'s category');

    assertThrows(static fn() => $work->deleteTask(1, 3), 'Task with entries cannot be deleted');
    $work->deleteTask(1, 2);
    $work->deleteCategory(1, 3);
    $remaining = (int) $pdo->query('SELECT COUNT(*) FROM categories WHERE user_id = 1')->fetchColumn();
    assertTrue($remaining === 2, 'Categories without entries can be deleted');

    unlink($path);
}

function testResumeTask(): void {
    [$db, $path] = setupDb();
    $pdo = $db->pdo();
    $now = time();
    $pdo->exec("INSERT INTO users (email,name,timezone,theme,created_at_utc) VALUES ('r@test','R','UTC','system',$now),('o@test','O','UTC','system',$now)");
    $pdo->exec("INSERT INTO categories (user_id,name,created_at_utc) VALUES (1,'Build',$now),(2,'Theirs',$now)");
    $pdo->exec("INSERT INTO tasks (user_id,category_id,name,created_at_utc) VALUES (1,1,'Code',$now),(1,1,'Review',$now),(2,2,'X',$now)");
    $pdo->exec("INSERT INTO time_entries (user_id,task_id,started_at_utc,ended_at_utc,created_at_utc,updated_at_utc) VALUES (1,1,100,200,$now,$now)");

    $work = new WorkService($db);
    $work->resumeTask(1, 1);
    $running = $work->runningEntry(1);
    assertTrue($running !== null && (int) $running['task_id'] === 1, 'Resume should start a new running entry for the task');
    assertTrue((int) $pdo->query('SELECT COUNT(*) FROM time_entries WHERE task_id = 1')->fetchColumn() === 2, 'Resume should create a new entry, not reopen the old one');

    $work->resumeTask(1, 1);
    assertTrue((int) $pdo->query('SELECT COUNT(*) FROM time_entries WHERE user_id = 1')->fetchColumn() === 2, 'Resuming the running task should be a no-op');

    $work->resumeTask(1, 2);
    $running = $work->runningEntry(1);
    assertTrue($running !== null && (int) $running['task_id'] === 2, 'Resume should switch the running timer to the other task');
    $open = (int) $pdo->query('SELECT COUNT(*) FROM time_entries WHERE user_id = 1 AND ended_at_utc IS NULL')->fetchColumn();
    assertTrue($open === 1, 'Previous running timer should be stopped when resuming another task');

    assertThrows(static fn() => $work->resumeTask(1, 3), 'Cannot resume another user\'s task');
    assertTrue((int) $work->runningEntry(1)['task_id'] === 2, 'Failed resume must not stop the current timer');

    unlink($path);
}

function testCsrfTokenSurvivesSessionLoss(): void {
    $_SESSION = [];
    $_COOKIE = [];
    $csrf = new App\Csrf('_csrf_token', 'hourflint_csrf', 3600, false);

    $token = $csrf->token();
    assertTrue(strlen($token) === 64, 'CSRF token should be 64 hex chars');
    assertTrue($csrf->validate($token), 'Fresh token should validate');
    assertTrue(!$csrf->validate('x'), 'Garbage token must fail');
    assertTrue(!$csrf->validate(null), 'Missing token must fail');
    assertTrue(!$csrf->validate(str_repeat('a', 64)), 'Unknown well-formed token must fail');

    // Simulate the server-side session being garbage-collected while the page
    // (and its embedded token) stays open in the browser for hours.
    $_SESSION = [];
    assertTrue($csrf->validate($token), 'Token from an open page must still validate after session loss');
    assertTrue(($_SESSION['_csrf_token'] ?? null) === $token, 'Session token should be re-synced from cookie');
    assertTrue($csrf->token() === $token, 'Re-rendering after session loss must reuse the same token');

    // Without the cookie (e.g. cross-site request without credentials) and session, nothing validates.
    $_SESSION = [];
    $_COOKIE = [];
    assertTrue(!$csrf->validate($token), 'Token must fail when neither session nor cookie hold it');

    // Tampered cookie values are ignored.
    $_COOKIE['hourflint_csrf'] = '<script>';
    assertTrue(!$csrf->validate('<script>'), 'Malformed cookie token must be ignored');

    // An intact session is checked against its own token only, never the cookie.
    $_SESSION = [];
    $_COOKIE = [];
    $sessionToken = $csrf->token();
    $_COOKIE['hourflint_csrf'] = str_repeat('b', 64);
    assertTrue(!$csrf->validate(str_repeat('b', 64)), 'Cookie token must not override an existing session token');
    assertTrue($csrf->validate($sessionToken), 'Session token must still validate');

    // Rotation on login invalidates the pre-login token.
    $before = $csrf->token();
    $after = $csrf->rotate();
    assertTrue($before !== $after, 'rotate() must issue a new token');
    assertTrue(!$csrf->validate($before), 'Pre-rotation token must no longer validate');
    assertTrue($csrf->validate($after), 'Rotated token must validate');

    // Logout clears both copies so the next user gets a fresh token.
    $csrf->clear();
    assertTrue(!isset($_SESSION['_csrf_token']) && !isset($_COOKIE['hourflint_csrf']), 'clear() must remove session and cookie token');
    assertTrue(!$csrf->validate($after), 'Cleared token must not validate');
    assertTrue($csrf->token() !== $after, 'Token after logout must be new');

    $_SESSION = [];
    $_COOKIE = [];
}

function testIsUnderBasePath(): void {
    assertTrue(UrlPath::isUnderBasePath('/anything', ''), 'Root mount contains every path');
    assertTrue(UrlPath::isUnderBasePath('/hourflint', '/hourflint'), 'Base path itself is under base');
    assertTrue(UrlPath::isUnderBasePath('/hourflint/settings', '/hourflint'), 'Child path is under base');
    assertTrue(!UrlPath::isUnderBasePath('/other-app/page', '/hourflint'), 'Sibling app is not under base');
    assertTrue(!UrlPath::isUnderBasePath('/hourflint2/page', '/hourflint'), 'Prefix-only match is not under base');
}

function testMailerConfigurationCheck(): void {
    $placeholder = new App\Mail\NativeMailer('no-reply@example.com', 'Hourflint');
    assertTrue($placeholder->configurationError() !== null, 'example.com sender must be flagged');
    assertTrue((new App\Mail\NativeMailer('a@mail.example.org', 'X'))->configurationError() !== null, 'example.org subdomain must be flagged');
    assertTrue((new App\Mail\NativeMailer('', 'X'))->configurationError() !== null, 'Empty sender must be flagged');
    assertTrue((new App\Mail\NativeMailer('not-an-email', 'X'))->configurationError() !== null, 'Invalid sender must be flagged');
    assertTrue((new App\Mail\NativeMailer('no-reply@vibgy.com', 'X'))->configurationError() === null, 'Real-domain sender must pass');
    assertTrue((new App\Mail\NativeMailer('no-reply@notexample.com', 'X'))->configurationError() === null, 'Lookalike domain must not be flagged');

    // Misconfigured sender: fail before any challenge is created, with a clear message.
    [$db, $path] = setupDb();
    $prevLog = ini_set('error_log', sys_get_temp_dir() . '/hourflint_test_errors.log');
    $auth = new AuthService($db, $placeholder, baseSecurity());
    $res = $auth->requestOtp('register', 'cfg@example.com', 'Cfg', '127.0.0.20', 'test');
    assertTrue($res['ok'] === false, 'Misconfigured mailer must fail the OTP request');
    assertTrue(str_contains((string) $res['error'], 'not set up'), 'User must see a configuration message');
    $count = (int) $db->pdo()->query("SELECT COUNT(*) FROM otp_challenges")->fetchColumn();
    assertTrue($count === 0, 'No OTP challenge should be stored when mail is misconfigured');

    // Send failure: challenge is retired so the cooldown does not block a retry.
    $failing = new class implements App\Mail\Mailer {
        public bool $fail = true;
        public function configurationError(): ?string { return null; }
        public function send(string $to, string $subject, string $body): bool { return !$this->fail; }
    };
    $security = array_merge(baseSecurity(), ['otp_resend_cooldown_seconds' => 60]);
    $auth2 = new AuthService($db, $failing, $security);
    $first = $auth2->requestOtp('register', 'retry@example.com', 'Retry', '127.0.0.21', 'test');
    assertTrue($first['ok'] === false && !isset($first['code']), 'Failed send must not report success or expose a code');
    $failing->fail = false;
    $second = $auth2->requestOtp('register', 'retry@example.com', 'Retry', '127.0.0.21', 'test');
    assertTrue($second['ok'] === true, 'Retry after a failed send must not hit the resend cooldown');

    $left = $auth2->resendCooldownSeconds('register', ' Retry@Example.com ');
    assertTrue($left >= 55 && $left <= 60, 'Remaining cooldown should be reported after a successful send (got ' . $left . ')');
    assertTrue($auth2->resendCooldownSeconds('login', 'retry@example.com') === 0, 'Cooldown is per purpose');
    assertTrue($auth2->resendCooldownSeconds('register', '') === 0, 'Empty email has no cooldown');

    ini_set('error_log', $prevLog === false ? '' : $prevLog);
    unlink($path);
}

function testReviewFixes(): void {
    [$db, $path] = setupDb();
    $log = sys_get_temp_dir() . '/mail_' . bin2hex(random_bytes(3)) . '.log';
    $prevLog = ini_set('error_log', sys_get_temp_dir() . '/hourflint_test_errors.log');
    $auth = new AuthService($db, new LogMailer($log), baseSecurity());

    // Empty name is rejected before any code is created.
    $noName = $auth->requestOtp('register', 'noname@example.com', '   ', '127.0.0.30', 'test');
    assertTrue($noName['ok'] === false && $noName['error'] === 'Name is required.', 'Blank register name must be rejected up front');
    $count = (int) $db->pdo()->query("SELECT COUNT(*) FROM otp_challenges WHERE email = 'noname@example.com'")->fetchColumn();
    assertTrue($count === 0, 'No challenge for a blank name');

    // Registering an existing email: same response as success, notice email instead of a code.
    $reg = $auth->requestOtp('register', 'taken@example.com', 'Taken', '127.0.0.31', 'test');
    assertTrue($auth->verifyOtp('register', 'taken@example.com', (string) $reg['code'], 'Taken')['ok'] === true, 'Setup: account created');
    $dup = $auth->requestOtp('register', 'Taken@Example.com', 'Other', '127.0.0.31', 'test');
    assertTrue($dup['ok'] === true && !isset($dup['code']), 'Existing-email register must look like a normal send');
    $lines = array_map(static fn($l) => json_decode($l, true), array_filter(explode("\n", (string) file_get_contents($log))));
    $last = end($lines);
    assertTrue($last['subject'] === 'Your Hourflint account' && !preg_match('/\d{6}/', (string) $last['body']), 'Existing account gets a notice without a code');

    // A failed resend keeps the code the user already received.
    $flaky = new class implements App\Mail\Mailer {
        public bool $fail = false;
        public function configurationError(): ?string { return null; }
        public function send(string $to, string $subject, string $body): bool { return !$this->fail; }
    };
    $auth2 = new AuthService($db, $flaky, baseSecurity());
    $first = $auth2->requestOtp('register', 'keep@example.com', 'Keep', '127.0.0.32', 'test');
    $flaky->fail = true;
    $resend = $auth2->requestOtp('register', 'keep@example.com', 'Keep', '127.0.0.32', 'test');
    assertTrue($resend['ok'] === false, 'Setup: resend fails');
    assertTrue($auth2->verifyOtp('register', 'keep@example.com', (string) $first['code'], 'Keep')['ok'] === true, 'Original code must still work after a failed resend');

    // A successful resend still retires the previous code.
    $flaky->fail = false;
    $a = $auth2->requestOtp('register', 'rotate@example.com', 'Rotate', '127.0.0.33', 'test');
    $b = $auth2->requestOtp('register', 'rotate@example.com', 'Rotate', '127.0.0.33', 'test');
    assertTrue($a['code'] === $b['code'] || $auth2->verifyOtp('register', 'rotate@example.com', (string) $a['code'], 'Rotate')['ok'] === false, 'Old code must stop working after a successful resend');
    assertTrue($auth2->verifyOtp('register', 'rotate@example.com', (string) $b['code'], 'Rotate')['ok'] === true, 'New code works after resend');

    // Strict local date parsing: no current-clock seconds, no overflow.
    assertTrue(Util::localToUtc('2026-01-01T10:00', 'UTC') === gmmktime(10, 0, 0, 1, 1, 2026), 'localToUtc must not add current seconds');
    assertTrue(Util::localToUtc('2026-02-31T10:00', 'UTC') === null, 'Overflowing date must be rejected');
    assertTrue(Util::localToUtc('2026-01-01T25:00', 'UTC') === null, 'Overflowing hour must be rejected');

    // Ownership errors are friendly RuntimeExceptions, not FK PDOExceptions.
    $work = new WorkService($db);
    $userId = (int) $db->pdo()->query("SELECT id FROM users WHERE email = 'taken@example.com'")->fetchColumn();
    $caught = null;
    try { $work->createManualEntry($userId, 99999, '2026-01-01T10:00', '2026-01-01T11:00', 'UTC'); } catch (Throwable $e) { $caught = $e; }
    assertTrue($caught instanceof RuntimeException && !($caught instanceof PDOException) && str_contains($caught->getMessage(), 'Task not found'), 'Unknown task must give a friendly error');
    $caught = null;
    try { $work->createTask($userId, 99999, 'X'); } catch (Throwable $e) { $caught = $e; }
    assertTrue($caught instanceof RuntimeException && str_contains($caught->getMessage(), 'Category not found'), 'Unknown category must give a friendly error');

    // Mail log masking.
    assertTrue(App\Mail\NativeMailer::maskAddress('vibgy@gmail.com') === 'vi***@gmail.com', 'Address masked');
    assertTrue(App\Mail\NativeMailer::maskAddress('a@b.co') === 'a***@b.co', 'Short local part masked');

    // Schema runs once, then is skipped until schema.sql changes.
    $version = (int) $db->pdo()->query('PRAGMA user_version')->fetchColumn();
    assertTrue($version > 0, 'Migration records a schema fingerprint');
    $db->migrate(dirname(__DIR__) . '/database/schema.sql');
    assertTrue((int) $db->pdo()->query('PRAGMA user_version')->fetchColumn() === $version, 'Re-running migrate keeps the same fingerprint');

    ini_set('error_log', $prevLog === false ? '' : $prevLog);
    unlink($path);
    @unlink($log);
}

function apiTestEnv(): array {
    [$db, $path] = setupDb();
    $log = sys_get_temp_dir() . '/mail_' . bin2hex(random_bytes(3)) . '.log';
    $auth = new AuthService($db, new LogMailer($log), baseSecurity());
    $tokens = new App\Services\ApiTokenService($db, $auth);
    $api = new App\Api\ApiController($db, $auth, new WorkService($db), new ReportService($db), $tokens, new App\Services\PreferenceService($db));
    return [$db, $path, $log, $auth, $tokens, $api];
}

function testApiBrowserSessionHistoryAndPreferences(): void {
    [$db, $path, $log, $auth, $tokens, $api] = apiTestEnv();
    $pdo = $db->pdo();
    $pdo->exec("INSERT INTO users (email,name,timezone,theme,created_at_utc) VALUES ('web@test','Web','UTC','system'," . time() . ")");
    $userId = (int) $pdo->lastInsertId();
    // Browser session: no bearer, user id resolved (and CSRF checked) by Application.
    $web = static function (string $method, string $route, array $body = [], array $query = [], ?string $bearer = null, ?int $sessionUser = null) use ($api, $userId): array {
        return $api->handle($method, '/api/v1' . $route, $query, $body, $bearer, '127.0.0.1', 'test', $sessionUser ?? $userId);
    };
    $iso = static fn(int $t): string => gmdate('Y-m-d\TH:i:s\Z', $t);

    [$status, $body] = $web('GET', '/me');
    assertTrue($status === 200 && $body['user']['id'] === $userId, 'Browser session authenticates API calls');
    assertTrue($body['preferences'] === ['history_range' => '24h', 'auto_stop_minutes' => 240], '/me includes default preferences');
    [$status] = $web('GET', '/me', [], [], 'hf_' . str_repeat('a', 48));
    assertTrue($status === 401, 'An invalid bearer token is rejected even with a session');
    [$status] = $web('GET', '/me', [], [], null, 999999);
    assertTrue($status === 401, 'A session for a missing user is rejected');
    [$status, $body] = $web('POST', '/auth/logout');
    assertTrue($status === 400 && $body['error']['code'] === 'bad_request', 'API logout needs a token, not a session');
    [$status] = $web('DELETE', '/me');
    assertTrue($status === 403 && $auth->findUserById($userId) !== null, 'A browser session cannot delete the account through the API');

    // Preferences.
    [$status, $body] = $web('PATCH', '/me', ['history_range' => '7d', 'auto_stop_minutes' => 90]);
    assertTrue($status === 200 && $body['preferences'] === ['history_range' => '7d', 'auto_stop_minutes' => 90], 'Preferences can be updated');
    [$status, $body] = $web('PATCH', '/me', ['auto_stop_minutes' => '0']);
    assertTrue($status === 200 && $body['preferences']['auto_stop_minutes'] === 0, 'Auto-stop can be turned off');
    foreach ([1441, -1, 'abc', 1.5, true, null] as $bad) {
        [$status] = $web('PATCH', '/me', ['auto_stop_minutes' => $bad]);
        assertTrue($status === 422, 'Invalid auto_stop_minutes is a 422: ' . var_export($bad, true));
    }
    [$status] = $web('PATCH', '/me', ['name' => 'Renamed', 'history_range' => '1y']);
    assertTrue($status === 422 && $auth->findUserById($userId)['name'] === 'Web', 'A bad preference rejects the whole update');

    // History: rolling window, completed entries only, clipped to the window.
    $now = time();
    [, $created] = $web('POST', '/tasks', ['category_name' => 'Work', 'name' => 'Build']);
    $taskId = $created['task']['id'];
    $web('POST', '/entries', ['task_id' => $taskId, 'started_at' => $iso($now - 7200), 'ended_at' => $iso($now - 5400)]);           // 30 min, 2h ago
    $web('POST', '/entries', ['task_id' => $taskId, 'started_at' => $iso($now - 90000), 'ended_at' => $iso($now - 82800)]);         // 25h ago -> 23h ago
    $web('POST', '/entries', ['task_id' => $taskId, 'started_at' => $iso($now - 3 * 86400), 'ended_at' => $iso($now - 3 * 86400 + 600)]);
    $web('POST', '/timer/start', ['task_id' => $taskId]);

    [$status, $body] = $web('GET', '/history');
    $entries = $body['categories'][0]['tasks'][0]['entries'] ?? [];
    assertTrue($status === 200 && $body['range'] === '7d' && $body['timezone'] === 'UTC', 'History defaults to the saved range');
    assertTrue(count($entries) === 3 && !in_array(true, array_column($entries, 'running'), true), 'History lists completed entries, not the running timer');

    [$status, $body] = $web('GET', '/history', [], ['range' => '24h']);
    $entries = $body['categories'][0]['tasks'][0]['entries'] ?? [];
    $clipped = array_values(array_filter($entries, static fn(array $e): bool => $e['duration_seconds'] === 7200));
    assertTrue($status === 200 && $body['range'] === '24h' && count($entries) === 2, 'A 24h history window holds the entries inside it');
    assertTrue(count($clipped) === 1 && abs($clipped[0]['seconds_in_range'] - 3600) <= 2, 'An entry crossing the window start is clipped, with its full duration kept');
    assertTrue(abs($body['total_seconds'] - (1800 + 3600)) <= 2 && $body['categories'][0]['name'] === 'Work', 'History totals add up per category');
    [$status, $body] = $web('GET', '/me');
    assertTrue($body['preferences']['history_range'] === '7d', 'Reading history does not change the saved range');
    [$status] = $web('GET', '/history', [], ['range' => '1y']);
    assertTrue($status === 422, 'Unknown history range is a 422');

    // Most recently used first, for the timer suggestions.
    // (A task with no entries counts as used when created, so give it an old entry.)
    [, $other] = $web('POST', '/tasks', ['category_name' => 'Admin', 'name' => 'Aardvark']);
    $web('POST', '/entries', ['task_id' => $other['task']['id'], 'started_at' => $iso($now - 2 * 86400), 'ended_at' => $iso($now - 2 * 86400 + 60)]);
    [, $body] = $web('GET', '/tasks', [], ['sort' => 'recent']);
    assertTrue(array_column($body['tasks'], 'id') === [$taskId, $other['task']['id']], 'sort=recent puts the task with the newest entry first');
    [, $body] = $web('GET', '/tasks');
    assertTrue($body['tasks'][0]['name'] === 'Aardvark', 'Tasks sort by category and name by default');
    [, $body] = $web('GET', '/categories', [], ['sort' => 'recent']);
    assertTrue(array_column($body['categories'], 'name') === ['Work', 'Admin'], 'sort=recent works for categories');
    [$status] = $web('GET', '/tasks', [], ['sort' => 'random']);
    assertTrue($status === 422, 'Unknown sort is a 422');

    // Report entries now carry their full duration too.
    [$status, $body] = $web('GET', '/reports', [], ['range' => '7d']);
    assertTrue($status === 200 && isset($body['overall']['categories'][0]['tasks'][0]['entries'][0]['duration_seconds']), 'Report entries include duration_seconds');
    assertTrue($body['start_defaulted'] === true, 'A report without a start says it used the default start');
    [, $body] = $web('GET', '/reports', [], ['range' => '7d', 'category_id' => (string) $other['task']['category_id']]);
    assertTrue($body['category_id'] === $other['task']['category_id'] && array_column($body['overall']['categories'], 'name') === ['Admin'], 'Reports can be filtered by category');
    [$status, $body] = $web('GET', '/activity', [], ['period' => 'last', 'category_id' => '', 'task_id' => '']);
    assertTrue($status === 200 && $body['total_seconds'] > 0 && isset($body['days'][0]['level']), 'Activity is available through the API');
    [$status] = $web('GET', '/activity', [], ['period' => 'soon']);
    assertTrue($status === 422, 'Unknown activity period is a 422');
    [, $body] = $web('GET', '/reports', [], ['range' => '7d', 'start' => '2026-01-05T09:00']);
    assertTrue($body['start_defaulted'] === false && str_starts_with($body['start'], '2026-01-05T09:00'), 'A given start is used and not flagged as default');

    unlink($path);
    @unlink($log);
}

function testActivity(): void {
    [$db, $path] = setupDb();
    $pdo = $db->pdo();
    $pdo->exec("INSERT INTO users (email,name,timezone,theme,created_at_utc) VALUES ('a@test','A','America/New_York','system',0), ('b@test','B','UTC','system',0)");
    $pdo->exec("INSERT INTO categories (user_id,name,created_at_utc) VALUES (1,'Build',0), (1,'Admin',0)");
    $pdo->exec("INSERT INTO tasks (user_id,category_id,name,created_at_utc) VALUES (1,1,'Code',0), (1,2,'Email',0)");
    $at = static fn(string $local): int => (new DateTimeImmutable($local, new DateTimeZone('America/New_York')))->getTimestamp();
    $add = static fn(int $task, string $from, string $to) => $pdo->exec("INSERT INTO time_entries (user_id,task_id,started_at_utc,ended_at_utc,created_at_utc,updated_at_utc) VALUES (1,$task,{$at($from)},{$at($to)},0,0)");
    $add(1, '2026-06-01 23:00', '2026-06-02 02:00'); // over midnight
    $add(2, '2026-06-02 09:00', '2026-06-02 10:00');
    $add(1, '2025-12-31 23:00', '2026-01-01 01:00'); // over new year
    $add(1, '2025-12-12 12:00', '2025-12-12 13:00'); // just over 12 months ago
    $now = $at('2026-12-12 22:30'); // already the 13th in UTC

    $reports = new ReportService($db);
    $seconds = static fn(array $activity): array => array_filter(array_column($activity['days'], 'seconds', 'date'));
    $last = $reports->activity(1, 'America/New_York', now: $now);
    assertTrue($last['periods'] === ['2022', '2023', '2024', '2025', 'last'], 'Activity offers the previous four years and the last 12 months');
    assertTrue($last['period'] === 'last' && count($last['days']) === 365, 'Activity defaults to the last 12 months');
    assertTrue($last['days'][0]['date'] === '2025-12-13' && $last['days'][364]['date'] === '2026-12-12', 'The last 12 months end today in the user\'s timezone');
    assertTrue($seconds($last) === ['2025-12-31' => 3600, '2026-01-01' => 3600, '2026-06-01' => 3600, '2026-06-02' => 10800], 'Entries are split at local midnight');
    assertTrue($last['total_seconds'] === 21600 && $last['active_days'] === 4, 'Activity totals add up');
    $levels = array_column($last['days'], 'level', 'date');
    assertTrue($levels['2026-06-02'] === 4 && $levels['2026-06-01'] === 2 && $levels['2026-06-03'] === 0, 'Levels are relative to a busy day');

    assertTrue($seconds($reports->activity(1, 'America/New_York', '2025', now: $now)) === ['2025-12-12' => 3600, '2025-12-31' => 3600], 'A year stops at its last day');
    assertTrue(count($reports->activity(1, 'America/New_York', '2024', now: $now)['days']) === 366, 'Leap years have 366 days');
    assertTrue($reports->activity(1, 'America/New_York', '1999', now: $now)['period'] === 'last', 'Unknown periods fall back to the last 12 months');
    assertTrue($seconds($reports->activity(1, 'America/New_York', categoryId: 2, now: $now)) === ['2026-06-02' => 3600], 'Activity can be filtered by category');
    assertTrue($seconds($reports->activity(1, 'America/New_York', taskId: 1, now: $now))['2026-06-02'] === 7200, 'Activity can be filtered by task');
    assertTrue($reports->activity(2, 'UTC', now: $now)['total_seconds'] === 0, 'Activity is per user');
    // Midnight does not exist on DST days here; every date must still appear once.
    $santiago = array_column($reports->activity(1, 'America/Santiago', '2025', now: $now)['days'], 'date');
    assertTrue(count($santiago) === 365 && count(array_unique($santiago)) === 365, 'DST at midnight does not skip or repeat days');

    unlink($path);
}

function testApiTokenLifecycle(): void {
    [$db, $path, $log, $auth, $tokens] = apiTestEnv();
    $pdo = $db->pdo();
    $now = time();
    $pdo->exec("INSERT INTO users (email,name,timezone,theme,created_at_utc) VALUES ('t@test','T','UTC','system',$now),('u@test','U','UTC','system',$now)");

    $created = $tokens->create(1, '  My script  ');
    assertTrue(preg_match('/^hf_[0-9a-f]{48}$/', $created['token']) === 1, 'Token has the hf_ format');
    assertTrue($created['name'] === 'My script', 'Token name is trimmed');
    assertTrue(str_starts_with($created['token'], $created['prefix']), 'Prefix is the start of the token');
    $stored = (string) $pdo->query('SELECT token_hash FROM api_tokens')->fetchColumn();
    assertTrue($stored === hash('sha256', $created['token']), 'Only the token hash is stored');

    $session = $tokens->authenticate($created['token']);
    assertTrue($session !== null && (int) $session['user']['id'] === 1, 'Valid token authenticates its user');
    assertTrue($pdo->query('SELECT last_used_at_utc FROM api_tokens')->fetchColumn() !== null, 'Use is recorded');
    assertTrue($tokens->authenticate('hf_' . str_repeat('0', 48)) === null, 'Unknown token is rejected');
    assertTrue($tokens->authenticate('not-a-token') === null, 'Malformed token is rejected');

    assertTrue(count($tokens->listForUser(1)) === 1 && $tokens->listForUser(2) === [], 'Tokens are listed per user');
    assertTrue($tokens->revoke(2, $created['id']) === false, 'Another user cannot revoke the token');
    assertTrue($tokens->revoke(1, $created['id']) === true, 'Owner can revoke the token');
    assertTrue($tokens->authenticate($created['token']) === null, 'Revoked token is rejected');

    // "Log out of other devices" revokes API tokens too.
    $second = $tokens->create(1, 'Phone');
    $auth->completeLogin(1, false, true, '127.0.0.1', 'test');
    assertTrue($tokens->authenticate($second['token']) === null, 'Logging out other devices revokes API tokens');

    // A token stamped with an old session version is rejected even if its row survived.
    $third = $tokens->create(1, 'Old');
    $pdo->exec('UPDATE user_security SET session_version = session_version + 1 WHERE user_id = 1');
    $fourth = $tokens->create(1, 'Current');
    assertTrue(array_column($tokens->listForUser(1), 'id') === [$fourth['id']], 'Tokens from an older session version are not listed');
    assertTrue((int) $pdo->query('SELECT COUNT(*) FROM api_tokens WHERE id = ' . $third['id'])->fetchColumn() === 0, 'Listing deletes tokens from an older session version');
    assertTrue($tokens->authenticate($third['token']) === null, 'Token from an older session version is rejected');

    unlink($path);
    @unlink($log);
}

function testApiTokenManagement(): void {
    [$db, $path, $log, $auth, $tokens, $api] = apiTestEnv();
    $pdo = $db->pdo();
    $now = time();
    $pdo->exec("INSERT INTO users (email,name,timezone,theme,created_at_utc) VALUES ('a@test','A','UTC','system',$now),('b@test','B','UTC','system',$now)");
    $call = static function (string $method, string $route, ?string $token, ?int $sessionUser = null) use ($api): array {
        return $api->handle($method, '/api/v1' . $route, [], [], $token, '127.0.0.1', 'test', $sessionUser);
    };

    $phone = $tokens->create(1, 'Phone');
    $laptop = $tokens->create(1, 'Laptop');
    $other = $tokens->create(2, 'B phone');

    // Listing.
    [$status, $body] = $call('GET', '/tokens', $phone['token']);
    assertTrue($status === 200 && array_column($body['tokens'], 'id') === [$laptop['id'], $phone['id']], 'GET /tokens lists only the caller\'s tokens, newest first');
    $byId = array_column($body['tokens'], null, 'id');
    assertTrue($byId[$phone['id']]['current'] === true && $byId[$laptop['id']]['current'] === false, 'current marks the token making the call');
    assertTrue($byId[$phone['id']]['name'] === 'Phone' && $byId[$phone['id']]['created_at'] === gmdate('Y-m-d\TH:i:s\Z', $phone['created_at_utc']), 'Token name and created_at are returned');
    assertTrue($byId[$phone['id']]['last_used_at'] !== null && $byId[$laptop['id']]['last_used_at'] === null, 'last_used_at is set once a token is used');
    assertTrue(array_keys($byId[$phone['id']]) === ['id', 'name', 'prefix', 'created_at', 'last_used_at', 'current'], 'Token entries have exactly the documented fields');
    assertTrue($byId[$phone['id']]['prefix'] === $phone['prefix'] && strlen($phone['prefix']) === 9, 'Token prefix (hf_ + 6 characters) is returned');
    $json = json_encode($body);
    foreach ([$phone, $laptop] as $t) {
        assertTrue(!str_contains($json, $t['token']) && !str_contains($json, hash('sha256', $t['token'])), 'Token values and hashes are never returned');
    }
    [$status] = $call('GET', '/tokens', null);
    assertTrue($status === 401, 'GET /tokens requires authentication');
    [$status] = $call('POST', '/tokens', $phone['token']);
    assertTrue($status === 405, 'POST /tokens is not allowed');

    // Browser session: may list (nothing is current) but not revoke.
    [$status, $body] = $call('GET', '/tokens', null, 1);
    assertTrue($status === 200 && count($body['tokens']) === 2 && !in_array(true, array_column($body['tokens'], 'current'), true), 'A browser session can list tokens, none current');
    [$status, $body] = $call('DELETE', '/tokens/' . $laptop['id'], null, 1);
    assertTrue($status === 403 && $body['error']['code'] === 'forbidden' && $tokens->authenticate($laptop['token']) !== null, 'A browser session cannot revoke tokens through the API');

    // Cross-user isolation and unknown ids.
    [$status, $body] = $call('DELETE', '/tokens/' . $other['id'], $phone['token']);
    assertTrue($status === 404 && $body['error']['code'] === 'not_found' && $tokens->authenticate($other['token']) !== null, 'Revoking another user\'s token is a 404 and leaves it working');
    [$status] = $call('DELETE', '/tokens/999999', $phone['token']);
    assertTrue($status === 404, 'Revoking an unknown token is a 404');
    [$status] = $call('GET', '/tokens/' . $laptop['id'], $phone['token']);
    assertTrue($status === 405, 'GET /tokens/{id} is not allowed');

    // Revoke another device, then the current one.
    [$status, $body] = $call('DELETE', '/tokens/' . $laptop['id'], $phone['token']);
    assertTrue($status === 204 && $body === null, 'Revoking one of your tokens is a 204');
    [$status] = $call('GET', '/me', $laptop['token']);
    assertTrue($status === 401, 'A revoked token gets a 401');
    [$status] = $call('DELETE', '/tokens/' . $laptop['id'], $phone['token']);
    assertTrue($status === 404, 'Revoking an already revoked token is a 404');
    [$status] = $call('DELETE', '/tokens/' . $phone['id'], $phone['token']);
    assertTrue($status === 204, 'Revoking the current token is allowed');
    [$status] = $call('GET', '/tokens', $phone['token']);
    assertTrue($status === 401, 'The current token stops working after revoking itself, like logout');
    [$status, $body] = $call('GET', '/tokens', $other['token']);
    assertTrue($status === 200 && count($body['tokens']) === 1 && $body['tokens'][0]['current'] === true, 'Other users\' tokens are untouched');

    unlink($path);
    @unlink($log);
}

function testApiFlow(): void {
    [$db, $path, $log, $auth, $tokens, $api] = apiTestEnv();
    $call = static function (string $method, string $route, array $body = [], ?string $token = null, array $query = []) use ($api): array {
        return $api->handle($method, '/api/v1' . $route, $query, $body, $token, '127.0.0.1', 'test');
    };
    $iso = static fn(int $t): string => gmdate('Y-m-d\TH:i:s\Z', $t);

    [$status, $body] = $call('GET', '');
    assertTrue($status === 200 && $body['version'] === '1', 'API root answers with its version');
    [$status] = $call('GET', '/me');
    assertTrue($status === 401, 'Protected endpoint requires a token');
    [$status] = $call('GET', '/me', [], 'hf_' . str_repeat('a', 48));
    assertTrue($status === 401, 'Unknown token is rejected');
    [$status] = $api->handle('GET', '/api/v2/me', [], [], null);
    assertTrue($status === 404, 'Unknown API version is a 404');

    // Register through the API: request a code, read it from the dev mail log, verify.
    [$status, $body] = $call('POST', '/auth/request-code', ['email' => 'api@example.com', 'purpose' => 'register', 'name' => 'Api User']);
    assertTrue($status === 202 && $body['status'] === 'sent', 'Code request accepted');
    [$status] = $call('POST', '/auth/request-code', ['email' => 'bad', 'purpose' => 'register', 'name' => 'X']);
    assertTrue($status === 422, 'Invalid email is a 422');
    [$status] = $call('POST', '/auth/request-code', ['email' => 'x@example.com', 'purpose' => 'admin']);
    assertTrue($status === 422, 'Unknown purpose is a 422');
    preg_match_all('/one-time code is: (\d{6})/', (string) file_get_contents($log), $codes);
    $code = (string) end($codes[1]);
    [$status] = $call('POST', '/auth/verify-code', ['email' => 'api@example.com', 'purpose' => 'register', 'name' => 'Api User', 'code' => $code === '000000' ? '111111' : '000000']);
    assertTrue($status === 401, 'Wrong code is a 401');
    [$status, $body] = $call('POST', '/auth/verify-code', ['email' => 'api@example.com', 'purpose' => 'register', 'name' => 'Api User', 'code' => $code, 'device_name' => 'Test runner']);
    assertTrue($status === 201 && $body['token_type'] === 'Bearer' && $body['user']['email'] === 'api@example.com', 'Verified code returns a bearer token and the user');
    $token = $body['token'];
    $userId = (int) $body['user']['id'];
    assertTrue($tokens->listForUser($userId)[0]['name'] === 'Test runner', 'Device name becomes the token name');

    [$status, $body] = $call('PATCH', '/me', ['timezone' => 'America/Toronto'], $token);
    assertTrue($status === 200 && $body['user']['timezone'] === 'America/Toronto', 'Profile timezone can be updated');
    [$status] = $call('PATCH', '/me', ['timezone' => 'Mars/Base'], $token);
    assertTrue($status === 422, 'Unknown timezone is rejected');
    [$status] = $call('PUT', '/me', [], $token);
    assertTrue($status === 405, 'Wrong method is a 405');
    [$status] = $call('GET', '/nope', [], $token);
    assertTrue($status === 404, 'Unknown endpoint is a 404');

    // Categories and tasks.
    [$status, $body] = $call('POST', '/categories', ['name' => 'Client work'], $token);
    assertTrue($status === 201 && $body['category']['name'] === 'Client work', 'Category created');
    $categoryId = $body['category']['id'];
    [$status, $body] = $call('POST', '/categories', ['name' => 'client WORK'], $token);
    assertTrue($status === 409 && $body['error']['code'] === 'conflict', 'Duplicate category (case-insensitive) is a 409');
    [$status, $body] = $call('POST', '/tasks', ['category_id' => $categoryId, 'name' => 'Landing page'], $token);
    assertTrue($status === 201 && $body['task']['category_id'] === $categoryId, 'Task created in a category');
    $taskId = $body['task']['id'];
    [$status, $body] = $call('POST', '/tasks', ['category_name' => 'Admin', 'name' => 'Email'], $token);
    assertTrue($status === 201 && $body['task']['category_name'] === 'Admin', 'Task and category created by name');
    $emailTaskId = $body['task']['id'];
    [$status] = $call('POST', '/tasks', ['category_id' => 99999, 'name' => 'X'], $token);
    assertTrue($status === 404, 'Task in an unknown category is a 404');
    [$status, $body] = $call('GET', '/tasks', [], $token, ['category_id' => (string) $categoryId]);
    assertTrue($status === 200 && count($body['tasks']) === 1, 'Tasks can be filtered by category');
    [$status, $body] = $call('PATCH', '/tasks/' . $taskId, ['name' => 'Landing page copy'], $token);
    assertTrue($status === 200 && $body['task']['name'] === 'Landing page copy', 'Task renamed');
    [$status] = $call('GET', '/tasks/99999', [], $token);
    assertTrue($status === 404, 'Unknown task is a 404');

    // Timer: start, switch, stop, with offline timestamps.
    [$status, $body] = $call('GET', '/timer', [], $token);
    assertTrue($status === 200 && $body['running'] === false && $body['entry'] === null, 'No timer running at first');
    $t0 = time() - 3600;
    [$status, $body] = $call('POST', '/timer/start', ['task_id' => $taskId, 'started_at' => $iso($t0)], $token);
    assertTrue($status === 200 && $body['running'] === true && $body['entry']['started_at'] === $iso($t0), 'Timer started at the given time');
    [$status] = $call('POST', '/timer/start', ['task_id' => $emailTaskId, 'started_at' => $t0 - 10], $token);
    assertTrue($status === 422, 'Cannot switch at a time before the running timer started');
    [$status, $body] = $call('POST', '/timer/start', ['task_id' => $emailTaskId, 'started_at' => $t0 + 1800], $token);
    assertTrue($status === 200 && $body['entry']['task_id'] === $emailTaskId, 'Starting another task switches the timer');
    [$status] = $call('POST', '/timer/start', ['task_id' => $taskId, 'started_at' => time() + 3600], $token);
    assertTrue($status === 422, 'Start time in the future is rejected');
    [$status, $body] = $call('POST', '/timer/stop', ['ended_at' => $t0 + 2400], $token);
    assertTrue($status === 200 && $body['running'] === false && $body['stopped']['duration_seconds'] === 600, 'Stop records the given end time');
    [$status, $body] = $call('POST', '/timer/start', ['category_name' => 'Client work', 'task_name' => 'Calls'], $token);
    assertTrue($status === 200 && $body['entry']['task_name'] === 'Calls', 'Start by names creates the task');
    sleep(1);
    $call('POST', '/timer/stop', [], $token);

    // Entries.
    [$status, $body] = $call('GET', '/entries', [], $token);
    assertTrue($status === 200 && count($body['entries']) === 3, 'Entries are listed');
    $first = end($body['entries']);
    assertTrue($first['task_id'] === $taskId && $first['ended_at'] === $iso($t0 + 1800), 'Switching ended the first entry at the switch time');
    [$status, $body] = $call('POST', '/entries', ['task_id' => $taskId, 'started_at' => '2026-01-05T09:00:00-05:00', 'ended_at' => '2026-01-05T10:30:00-05:00'], $token);
    assertTrue($status === 201 && $body['entry']['started_at'] === '2026-01-05T14:00:00Z' && $body['entry']['duration_seconds'] === 5400, 'Manual entry with offsets is stored in UTC');
    $entryId = $body['entry']['id'];
    [$status] = $call('POST', '/entries', ['task_id' => $taskId, 'started_at' => '2026-01-05T09:00:00', 'ended_at' => '2026-01-05T10:00:00'], $token);
    assertTrue($status === 422, 'Times without an offset are rejected');
    [$status] = $call('POST', '/entries', ['task_id' => $taskId, 'started_at' => 2000, 'ended_at' => 1000], $token);
    assertTrue($status === 422, 'End before start is rejected');
    [$status, $body] = $call('PATCH', '/entries/' . $entryId, ['ended_at' => '2026-01-05T15:00:00Z'], $token);
    assertTrue($status === 200 && $body['entry']['duration_seconds'] === 3600, 'Entry end can be edited');
    [$status] = $call('PATCH', '/entries/' . $entryId, ['ended_at' => null], $token);
    assertTrue($status === 422, 'A completed entry cannot be reopened');
    [$status, $body] = $call('GET', '/entries', [], $token, ['from' => '2026-01-05T00:00:00Z', 'to' => '2026-01-06T00:00:00Z']);
    assertTrue($status === 200 && count($body['entries']) === 1 && $body['entries'][0]['id'] === $entryId, 'Entries can be filtered by time');
    [$status] = $call('GET', '/entries', [], $token, ['limit' => '0']);
    assertTrue($status === 422, 'Invalid limit is rejected');

    // Deleting a task with entries is blocked; deleting the entry works.
    [$status, $body] = $call('DELETE', '/tasks/' . $taskId, [], $token);
    assertTrue($status === 422 && str_contains($body['error']['message'], 'Cannot delete'), 'Task with entries cannot be deleted');
    [$status, $body] = $call('DELETE', '/entries/' . $entryId, [], $token);
    assertTrue($status === 204 && $body === null, 'Entry deleted');
    [$status] = $call('GET', '/entries/' . $entryId, [], $token);
    assertTrue($status === 404, 'Deleted entry is gone');

    // Reports.
    [$status, $body] = $call('GET', '/reports', [], $token, ['range' => '7d', 'aggregate' => '24h']);
    assertTrue($status === 200 && $body['timezone'] === 'America/Toronto' && count($body['buckets']) === 7, 'Weekly report has 7 daily buckets');
    assertTrue($body['overall']['total_seconds'] > 0 && isset($body['overall']['categories'][0]['tasks'][0]['entries']), 'Report includes categories, tasks and entries');

    // Another user cannot see this user's data.
    $db->pdo()->exec("INSERT INTO users (email,name,timezone,theme,created_at_utc) VALUES ('other@test','O','UTC','system'," . time() . ")");
    $otherToken = $tokens->create((int) $db->pdo()->lastInsertId(), 'other')['token'];
    [$status] = $call('GET', '/tasks/' . $emailTaskId, [], $otherToken);
    assertTrue($status === 404, "Another user's task is not visible");
    [$status, $body] = $call('GET', '/entries', [], $otherToken);
    assertTrue($status === 200 && $body['entries'] === [], "Another user's entries are not listed");

    // Logout revokes the token.
    [$status] = $call('POST', '/auth/logout', [], $token);
    assertTrue($status === 204, 'Logout succeeds');
    [$status] = $call('GET', '/me', [], $token);
    assertTrue($status === 401, 'Token no longer works after logout');

    unlink($path);
    @unlink($log);
}

function testAccountDeletion(): void {
    [$db, $path, $log, $auth, $tokens, $api] = apiTestEnv();
    $pdo = $db->pdo();
    $call = static function (string $method, string $route, array $body = [], ?string $token = null) use ($api): array {
        return $api->handle($method, '/api/v1' . $route, [], $body, $token, '127.0.0.1', 'test');
    };

    // Two users with data in every per-user table.
    $makeUser = static function (string $email) use ($call, $log): array {
        $call('POST', '/auth/request-code', ['email' => $email, 'purpose' => 'register', 'name' => 'N']);
        preg_match_all('/one-time code is: (\d{6})/', (string) file_get_contents($log), $codes);
        [, $body] = $call('POST', '/auth/verify-code', ['email' => $email, 'purpose' => 'register', 'name' => 'N', 'code' => (string) end($codes[1])]);
        $token = $body['token'];
        $call('POST', '/timer/start', ['category_name' => 'Work', 'task_name' => 'Code'], $token);
        return [(int) $body['user']['id'], $token];
    };
    [$goneId, $goneToken] = $makeUser('gone@example.com');
    [$keptId] = $makeUser('kept@example.com');
    // "Log out of other devices" below revokes these first tokens; fresh ones follow.
    foreach ([$goneId, $keptId] as $id) {
        $auth->completeLogin($id, true, false, '127.0.0.1', 'test');
        $auth->completeLogin($id, false, true, '127.0.0.1', 'test'); // writes user_security
        (new App\Services\PreferenceService($db))->setAutoStopMinutes($id, 120);
    }
    foreach ([$goneId, $keptId] as $id) {
        (new App\Services\NewsService($db))->subscribe($id, 'settings', 'News?');
        (new App\Services\NewsService($db))->markAnswered($id);
    }
    $goneRemember = $auth->completeLogin($goneId, true, false, '127.0.0.1', 'test')['remember'];
    $goneToken = $tokens->create($goneId, 'API')['token'];
    $secondGoneToken = $tokens->create($goneId, 'Phone')['token'];
    $keptToken = $tokens->create($keptId, 'API')['token'];
    $auth->requestOtp('login', 'gone@example.com', null, '127.0.0.9', 'test'); // pending code
    // A stray challenge with user_id NULL but the user's email must go too.
    $pdo->exec("UPDATE otp_challenges SET user_id = NULL WHERE email = 'gone@example.com' AND purpose = 'register'");

    $userTables = ['categories', 'tasks', 'time_entries', 'api_tokens', 'remember_tokens', 'user_security', 'user_preferences', 'news_subscriptions', 'news_answers'];
    $countFor = static function (int $id) use ($pdo, $userTables): array {
        $counts = [];
        foreach ($userTables as $table) {
            $counts[$table] = (int) $pdo->query("SELECT COUNT(*) FROM $table WHERE user_id = $id")->fetchColumn();
        }
        $counts['users'] = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE id = $id")->fetchColumn();
        return $counts;
    };
    $before = $countFor($goneId);
    assertTrue(!in_array(0, $before, true), 'Setup puts the deleted user in every table: ' . json_encode($before));
    $keptBefore = $countFor($keptId);
    $keptOtp = (int) $pdo->query("SELECT COUNT(*) FROM otp_challenges WHERE email = 'kept@example.com'")->fetchColumn();

    // Unauthenticated deletion is a 401.
    [$status, $body] = $call('DELETE', '/me');
    assertTrue($status === 401 && $body['error']['code'] === 'unauthenticated', 'DELETE /me without a token is a 401');

    $mailBefore = (string) file_get_contents($log);
    [$status, $body] = $call('DELETE', '/me', [], $goneToken);
    assertTrue($status === 204 && $body === null, 'DELETE /me answers 204 with no body');

    assertTrue(array_sum($countFor($goneId)) === 0, 'No rows of the deleted user remain: ' . json_encode($countFor($goneId)));
    assertTrue((int) $pdo->query("SELECT COUNT(*) FROM otp_challenges WHERE email = 'gone@example.com' OR user_id = $goneId")->fetchColumn() === 0, 'Sign-in codes for the deleted email are removed');
    $leftovers = 0;
    foreach (['users', 'otp_challenges', 'remember_tokens', 'api_tokens'] as $table) {
        foreach ($pdo->query("SELECT * FROM $table")->fetchAll() as $row) {
            $leftovers += str_contains(json_encode($row), 'gone@example.com') ? 1 : 0;
        }
    }
    assertTrue($leftovers === 0, 'The deleted email appears nowhere in the database');

    [$status] = $call('GET', '/me', [], $goneToken);
    assertTrue($status === 401, 'The token used to delete no longer works');
    [$status] = $call('GET', '/me', [], $secondGoneToken);
    assertTrue($status === 401, 'Every other token of the deleted user is rejected');
    [$status] = $call('DELETE', '/me', [], $goneToken);
    assertTrue($status === 401, 'Deleting again is a 401, never a 404/405');
    assertTrue($auth->loginFromRememberToken($goneRemember['selector'] . ':' . $goneRemember['validator']) === null, 'Remember-me cookie cannot sign back in');

    assertTrue($countFor($keptId) === $keptBefore, 'Another user keeps all their rows');
    assertTrue((int) $pdo->query("SELECT COUNT(*) FROM otp_challenges WHERE email = 'kept@example.com'")->fetchColumn() === $keptOtp, "Another user's sign-in codes are untouched");
    [$status, $body] = $call('GET', '/timer', [], $keptToken);
    assertTrue($status === 200 && $body['running'] === true, "Another user's running timer is untouched");

    $mailAfter = substr((string) file_get_contents($log), strlen($mailBefore));
    assertTrue(str_contains($mailAfter, 'Your Hourflint account was deleted') && str_contains($mailAfter, 'gone@example.com'), 'A deletion notice is emailed');

    // The email address can register again as a new, empty account.
    [$newId] = $makeUser('gone@example.com');
    assertTrue($newId !== $goneId && (int) $pdo->query("SELECT COUNT(*) FROM time_entries WHERE user_id = $newId")->fetchColumn() === 1, 'Re-registering starts a fresh account');

    // A failing mailer never blocks or undoes the deletion.
    $throwing = new class implements App\Mail\Mailer {
        public function configurationError(): ?string { return null; }
        public function send(string $to, string $subject, string $body): bool { throw new RuntimeException('smtp down'); }
    };
    $quietAuth = new AuthService($db, $throwing, baseSecurity());
    $errorLog = ini_set('error_log', sys_get_temp_dir() . '/hourflint_test_errors.log');
    assertTrue($quietAuth->deleteAccount($newId) === true, 'Deletion succeeds even when the notice email fails');
    ini_set('error_log', (string) $errorLog);
    assertTrue($auth->findUserById($newId) === null, 'Account is gone despite the mail failure');
    assertTrue($quietAuth->deleteAccount($newId) === false, 'Deleting a missing account reports false');

    // Web form: confirmation must be the word DELETE.
    assertTrue(App\Application::isDeleteConfirmation('DELETE'), 'DELETE confirms');
    assertTrue(App\Application::isDeleteConfirmation(' DELETE '), 'Surrounding spaces are ignored');
    assertTrue(!App\Application::isDeleteConfirmation('delete'), 'Confirmation is case-sensitive');
    assertTrue(!App\Application::isDeleteConfirmation(''), 'Empty confirmation is rejected');
    assertTrue(!App\Application::isDeleteConfirmation(null), 'Missing confirmation is rejected');
    assertTrue(!App\Application::isDeleteConfirmation(['DELETE']), 'Array confirmation is rejected');

    unlink($path);
    @unlink($log);
}

function testMarkdownRendering(): void {
    $md = App\Blog\Markdown::class;

    $html = $md::toHtml("# Hello *world*\n\nSome **bold** and `<code>` text.\n\n## Hello world\n");
    assertTrue(str_contains($html, '<h1 id="hello-world">Hello <em>world</em></h1>'), 'Heading with anchor and inline formatting');
    assertTrue(str_contains($html, '<h2 id="hello-world-2">'), 'Duplicate heading ids get a suffix');
    assertTrue(str_contains($html, '<strong>bold</strong>') && str_contains($html, '<code>&lt;code&gt;</code>'), 'Bold and escaped code span');

    $html = $md::toHtml("<script>alert(1)</script>\n\n[x](javascript:alert(1)) [ok](https://example.com/a_b_c?q=1&r=2) [rel](/blog)");
    assertTrue(!str_contains($html, '<script>') && str_contains($html, '&lt;script&gt;'), 'Raw HTML is escaped');
    assertTrue(!str_contains($html, 'javascript:'), 'javascript: links are dropped');
    assertTrue(str_contains($html, '<a href="https://example.com/a_b_c?q=1&amp;r=2" rel="noopener">ok</a>'), 'External link keeps its URL intact');
    assertTrue(str_contains($html, '<a href="/blog">rel</a>'), 'Relative link is allowed');

    $html = $md::toHtml("- one\n- two\n\n1. first\n2. second\n\n> quoted\n\n```php\necho '<b>';\n```\n\n---");
    assertTrue(str_contains($html, '<ul><li>one</li><li>two</li></ul>'), 'Unordered list');
    assertTrue(str_contains($html, '<ol><li>first</li><li>second</li></ol>'), 'Ordered list');
    assertTrue(str_contains($html, '<blockquote><p>quoted</p></blockquote>'), 'Blockquote');
    assertTrue(str_contains($html, '<pre><code class="language-php">echo &#039;&lt;b&gt;&#039;;</code></pre>'), 'Fenced code is escaped');
    assertTrue(str_contains($html, '<hr>'), 'Horizontal rule');
    assertTrue($md::toText('A [link](/x) and **bold**') === 'A link and bold', 'Plain text extraction');
}

function testBlogRepository(): void {
    $dir = sys_get_temp_dir() . '/hourflint_blog_' . bin2hex(random_bytes(4));
    mkdir($dir);
    $future = gmdate('Y-m-d', time() + 86400 * 2);
    file_put_contents($dir . '/2026-01-02-first-post.md', "---\ntitle: First post\ndescription: The first.\ndate: 2026-01-02\ntags: a, b\n---\n\n# Hi\n\nBody text.");
    file_put_contents($dir . '/2026-02-01-second.md', "---\ntitle: \"Second\"\ndate: 2026-02-01\nslug: Custom Slug!\n---\nWords here.");
    file_put_contents($dir . '/draft.md', "---\ntitle: Draft\ndate: 2026-01-01\ndraft: true\n---\nHidden.");
    file_put_contents($dir . '/future.md', "---\ntitle: Future\ndate: {$future}\n---\nLater.");
    file_put_contents($dir . '/broken.md', "No front matter here.");

    $prevLog = ini_get('error_log');
    ini_set('error_log', sys_get_temp_dir() . '/hourflint_blog_test.log');
    $repo = new App\Blog\BlogRepository($dir);
    $posts = $repo->all();
    ini_set('error_log', $prevLog === false ? '' : $prevLog);

    assertTrue(count($posts) === 2, 'Drafts, future and broken posts are hidden');
    assertTrue($posts[0]['slug'] === 'custom-slug' && $posts[1]['slug'] === 'first-post', 'Newest first; slug from front matter or file name');
    assertTrue($posts[0]['title'] === 'Second' && $posts[0]['description'] === 'Words here.', 'Quotes are stripped and description falls back to the body');
    assertTrue($posts[1]['tags'] === ['a', 'b'] && $posts[1]['reading_minutes'] === 1, 'Tags and reading time');
    $post = $repo->find('first-post');
    assertTrue($post !== null && str_contains($post['html'], '<h1 id="hi">Hi</h1>'), 'find() renders the body');
    assertTrue($repo->find('draft') === null && $repo->find('nope') === null, 'Hidden and unknown posts are not found');

    // The posts shipped in content/blog parse.
    $shipped = (new App\Blog\BlogRepository(dirname(__DIR__) . '/content/blog'))->all();
    assertTrue(count($shipped) >= 3, 'Shipped blog posts have valid front matter');

    array_map('unlink', glob($dir . '/*.md') ?: []);
    rmdir($dir);
}

function testTimerTimestampsInWorkService(): void {
    [$db, $path] = setupDb();
    $pdo = $db->pdo();
    $now = time();
    $pdo->exec("INSERT INTO users (email,name,timezone,theme,created_at_utc) VALUES ('w@test','W','UTC','system',$now)");
    $work = new WorkService($db);
    $taskId = $work->resolveOrCreateTask(1, 'Build', 'Code');
    assertTrue($work->resolveOrCreateTask(1, 'build', 'CODE') === $taskId, 'resolveOrCreateTask reuses names case-insensitively');
    assertThrows(static fn() => $work->resolveOrCreateTask(1, '', 'X'), 'Category name is required');

    $work->resumeTask(1, $taskId, $now - 600);
    assertTrue((int) $work->runningEntry(1)['started_at_utc'] === $now - 600, 'resumeTask honours the start time');
    assertThrows(static fn() => $work->stopTimer(1, $now - 700), 'Cannot stop before the timer started');
    $work->stopTimer(1, $now - 60);
    $entry = $work->listEntries(1, null, null, null, 10)[0];
    assertTrue((int) $entry['ended_at_utc'] === $now - 60, 'stopTimer honours the stop time');
    assertTrue($work->deleteEntry(1, (int) $entry['id']) === true && $work->deleteEntry(1, (int) $entry['id']) === false, 'deleteEntry reports whether it deleted');

    unlink($path);
}

function testPreferencesTrimAndAutoStop(): void {
    [$db, $path] = setupDb();
    $pdo = $db->pdo();
    $now = time();
    $pdo->exec("INSERT INTO users (email,name,timezone,theme,created_at_utc) VALUES ('p@test','P','UTC','system',$now),('q@test','Q','UTC','system',$now)");
    $prefs = new \App\Services\PreferenceService($db);
    $work = new WorkService($db);

    $defaults = $prefs->get(1);
    assertTrue($defaults['history_range'] === '24h' && $defaults['auto_stop_minutes'] === 240, 'Defaults are 24h history and 4h auto-stop');
    $prefs->setHistoryRange(1, '7d');
    $prefs->setAutoStopMinutes(1, 90);
    assertTrue($prefs->get(1) === ['history_range' => '7d', 'auto_stop_minutes' => 90], 'Preferences persist');
    $prefs->setHistoryRange(1, 'bogus');
    assertTrue($prefs->get(1)['history_range'] === '24h', 'Unknown range is stored as the default');
    $prefs->setAutoStopMinutes(1, 99999);
    assertTrue($prefs->get(1)['auto_stop_minutes'] === 1440, 'Auto-stop is capped at 24h');
    $prefs->setAutoStopMinutes(1, -5);
    assertTrue($prefs->get(1)['auto_stop_minutes'] === 0, 'Negative auto-stop means off');
    assertTrue($prefs->get(2)['history_range'] === '24h', 'Preferences are per user');

    // Trim the end of a completed entry.
    $taskId = $work->resolveOrCreateTask(1, 'Build', 'Code');
    $entryId = $work->createEntryUtc(1, $taskId, $now - 7200, $now);
    $work->trimEntryEnd(1, $entryId, 600);
    assertTrue((int) $work->findEntry(1, $entryId)['ended_at_utc'] === $now - 600, 'Trim moves the end earlier');
    assertThrows(static fn() => $work->trimEntryEnd(1, $entryId, 7200), 'Cannot trim to zero length');
    assertThrows(static fn() => $work->trimEntryEnd(2, $entryId, 60), "Cannot trim another user's entry");
    assertThrows(static fn() => $work->trimEntryEnd(1, $entryId, 0), 'Must subtract something');

    // Entries cannot end in the future (History would clip them at now).
    $later = gmdate('Y-m-d\TH:i', $now + 3600);
    $earlier = gmdate('Y-m-d\TH:i', $now - 3600);
    assertThrows(static fn() => $work->updateEntry(1, $entryId, $earlier, $later, 'UTC'), 'Edit cannot end in the future');
    assertThrows(static fn() => $work->createManualEntry(1, $taskId, $earlier, $later, 'UTC'), 'Manual entry cannot end in the future');
    assertThrows(static fn() => $work->createEntryUtc(1, $taskId, $now - 60, $now + 3600), 'API entry cannot end in the future');
    assertThrows(static fn() => $work->updateEntryUtc(1, $entryId, $taskId, $now - 60, $now + 3600), 'API edit cannot end in the future');
    $work->updateEntry(1, $entryId, $earlier, gmdate('Y-m-d\TH:i', $now + 30), 'UTC');
    assertTrue((int) $work->findEntry(1, $entryId)['ended_at_utc'] > $now - 60, 'An end in the current minute is allowed');
    $work->updateEntryUtc(1, $entryId, $taskId, $now - 7200, $now - 600);

    // Auto-stop: off, not yet due, then due.
    $work->resumeTask(1, $taskId, $now - 5 * 3600);
    assertTrue($work->applyAutoStop(1, $now) === null && $work->runningEntry(1) !== null, 'Auto-stop off leaves the timer running');
    $work->stopTimer(1);
    $prefs->setAutoStopMinutes(1, 240);
    $work->resumeTask(1, $taskId, $now - 3 * 3600);
    assertTrue($work->applyAutoStop(1, $now) === null, 'Timer under the limit keeps running');
    $running = $work->runningEntry(1);
    assertTrue($work->applyAutoStop(1, $now + 3600) === 240, 'Timer at the limit is stopped');
    assertTrue($work->runningEntry(1) === null, 'No timer runs after auto-stop');
    assertTrue((int) $work->findEntry(1, (int) $running['id'])['ended_at_utc'] === (int) $running['started_at_utc'] + 4 * 3600, 'Auto-stop ends the entry at start + limit');

    unlink($path);
}

function testLateTimerRequestsAndAutoStop(): void {
    [$db, $path, $log, $auth, $tokens, $api] = apiTestEnv();
    $pdo = $db->pdo();
    $prefs = new App\Services\PreferenceService($db);
    $limit = 4 * 3600; // the default auto-stop

    // Each case gets its own user, with tasks A and B and a timer clock $t0 six hours ago.
    $case = static function () use ($pdo, $api): array {
        static $n = 0;
        $n++;
        $pdo->exec("INSERT INTO users (email,name,timezone,theme,created_at_utc) VALUES ('late$n@test','Late','UTC','system'," . time() . ")");
        $userId = (int) $pdo->lastInsertId();
        $call = static fn(string $method, string $route, array $body = []): array
            => $api->handle($method, '/api/v1' . $route, [], $body, null, '127.0.0.1', 'test', $userId);
        $start = static fn(string $task, ?int $at = null): array
            => $call('POST', '/timer/start', ['category_name' => 'Work', 'task_name' => $task] + ($at === null ? [] : ['started_at' => $at]));
        // Entries as [task, start, end], read directly so that looking does not auto-stop.
        $entries = static fn(): array => array_map(
            static fn(array $r): array => [$r[0], (int) $r[1], $r[2] === null ? null : (int) $r[2]],
            $pdo->query("SELECT t.name, e.started_at_utc, e.ended_at_utc FROM time_entries e JOIN tasks t ON t.id = e.task_id WHERE e.user_id = $userId ORDER BY e.id")->fetchAll(PDO::FETCH_NUM)
        );
        return [$userId, $call, $start, $entries, time() - 6 * 3600];
    };

    [, $call, $start, $entries, $t0] = $case();
    $start('A', $t0);
    [$status, $body] = $call('POST', '/timer/stop', ['ended_at' => $t0 + 1500]);
    assertTrue($status === 200 && $body['stopped']['duration_seconds'] === 1500, 'A late stop returns the entry it stopped');
    assertTrue($entries() === [['A', $t0, $t0 + 1500]], 'Late start and stop within the limit keep the times sent');

    [, $call, $start, $entries, $t0] = $case();
    $start('A', $t0);
    $start('B', $t0 + 1500);
    assertTrue($entries() === [['A', $t0, $t0 + 1500], ['B', $t0 + 1500, null]], 'A late switch ends the first entry at the switch time');
    $call('GET', '/timer');
    assertTrue($entries()[1] === ['B', $t0 + 1500, $t0 + 1500 + $limit], 'A late start already past its limit is auto-stopped by the next request');

    foreach ([$limit, $limit + 600] as $after) {
        [, $call, $start, $entries, $t0] = $case();
        $start('A', $t0);
        $call('POST', '/timer/stop', ['ended_at' => $t0 + $after]);
        assertTrue($entries() === [['A', $t0, $t0 + $limit]], 'A late stop at or after the limit is capped at the limit');
    }

    [, $call, $start, $entries, $t0] = $case();
    $start('A', $t0);
    $start('B', $t0 + $limit + 600);
    assertTrue($entries() === [['A', $t0, $t0 + $limit], ['B', $t0 + $limit + 600, null]], 'A switch after the limit caps the first entry at the limit');

    [, $call, $start, $entries, $t0] = $case();
    $start('A', $t0);
    [$status] = $call('POST', '/timer/stop', ['ended_at' => $t0 - 60]);
    assertTrue($status === 422 && $entries() === [['A', $t0, null]], 'A late stop before the timer started is rejected');

    // Restarting the same task late: the forgotten timer ends there and a new entry starts.
    [$userId, $call, $start, $entries, $t0] = $case();
    $start('A', $t0);
    $restart = $t0 + 3 * 3600;
    [$status, $body] = $start('A', $restart);
    $restarted = [['A', $t0, $restart], ['A', $restart, null]];
    assertTrue($status === 200 && $body['running'] === true && $body['entry']['duration_seconds'] < $limit && $entries() === $restarted, 'A late restart of a forgotten task starts a new entry');
    $start('A', $restart);
    assertTrue($entries() === $restarted, 'Repeating a late restart changes nothing');
    $call('GET', '/timer');
    assertTrue($entries() === $restarted, 'A restarted timer under its limit keeps running');

    [, $call, $start, $entries, $t0] = $case();
    $start('A', $t0);
    $start('A', $t0);
    assertTrue($entries() === [['A', $t0, null]], 'Repeating a late start changes nothing');

    [, $call, $start, $entries] = $case();
    $recent = time() - 3600;
    $start('A', $recent);
    $start('A', $recent + 600);
    assertTrue($entries() === [['A', $recent, null]], 'Starting the running task again under its limit is a no-op');

    // Work queued offline from before a timer that was since forgotten is still saved.
    foreach (['B', 'A'] as $task) {
        [, $call, $start, $entries, $t0] = $case();
        $start('A', $t0);
        [$status] = $start($task, $t0 - 600);
        assertTrue($status === 200, 'A forgotten timer does not block an earlier late start');
        $call('POST', '/timer/stop', ['ended_at' => $t0 - 120]);
        assertTrue($entries() === [['A', $t0, $t0 + $limit], [$task, $t0 - 600, $t0 - 120]], 'Earlier offline work is kept and the forgotten timer ends at its limit');
    }
    [, $call, $start, $entries] = $case();
    $start('A', $recent);
    [$status] = $start('B', $recent - 600);
    assertTrue($status === 422 && $entries() === [['A', $recent, null]], 'A start before a timer still under its limit is rejected');

    // updated_at is when the change was saved, not the past time sent.
    foreach ([1500, $limit + 600] as $after) {
        foreach (['/timer/stop' => ['ended_at'], '/timer/start' => ['started_at', 'B']] as $route => $spec) {
            [$userId, $call, $start, $entries, $t0] = $case();
            $start('A', $t0);
            $saved = time();
            $call('POST', $route, [$spec[0] => $t0 + $after] + (isset($spec[1]) ? ['category_name' => 'Work', 'task_name' => $spec[1]] : []));
            $updated = (int) $pdo->query("SELECT updated_at_utc FROM time_entries WHERE user_id = $userId ORDER BY id LIMIT 1")->fetchColumn();
            assertTrue($updated >= $saved, "Late $route at +$after records when the entry was changed");
        }
    }

    // No explicit time: the forgotten timer ends at its limit, as for any request.
    [, $call, $start, $entries, $t0] = $case();
    $start('A', $t0);
    $call('POST', '/timer/stop');
    assertTrue($entries() === [['A', $t0, $t0 + $limit]], 'A stop without a time still auto-stops at the limit');
    [, $call, $start, $entries, $t0] = $case();
    $start('A', $t0);
    $start('B');
    assertTrue($entries()[0] === ['A', $t0, $t0 + $limit] && $entries()[1][2] === null, 'A switch without a time still auto-stops at the limit');

    // An entry that auto-stop already closed is not changed by a late stop.
    [, $call, $start, $entries, $t0] = $case();
    $start('A', $t0);
    $call('GET', '/timer');
    [$status, $body] = $call('POST', '/timer/stop', ['ended_at' => $t0 + 1500]);
    assertTrue($status === 200 && $body['stopped'] === null && $entries() === [['A', $t0, $t0 + $limit]], 'A late stop leaves an auto-stopped entry alone');

    // Over MCP, checking the token must not auto-stop the timer before the tool runs.
    [$userId, , , $entries, $t0] = $case();
    $mcp = new App\Mcp\McpServer($api);
    $token = $tokens->create($userId, 'mcp')['token'];
    $tool = static fn(string $name, array $args): array => $mcp->handle('POST', json_encode(
        ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $args]]
    ), $token);
    $iso = static fn(int $t): string => gmdate('Y-m-d\TH:i:s\Z', $t);
    $tool('start_timer', ['category_name' => 'Work', 'task_name' => 'A', 'started_at' => $iso($t0)]);
    $tool('start_timer', ['category_name' => 'Work', 'task_name' => 'B', 'started_at' => $iso($t0 + 1500)]);
    $tool('stop_timer', ['ended_at' => $iso($t0 + 3000)]);
    assertTrue($entries() === [['A', $t0, $t0 + 1500], ['B', $t0 + 1500, $t0 + 3000]], 'Late MCP switch and stop keep the times sent');

    [$userId, $call, $start, $entries, $t0] = $case();
    $prefs->setAutoStopMinutes($userId, 0);
    $start('A', $t0);
    $start('B', $t0 + $limit + 600);
    $call('POST', '/timer/stop', ['ended_at' => $t0 + $limit + 1200]);
    assertTrue($entries() === [['A', $t0, $t0 + $limit + 600], ['B', $t0 + $limit + 600, $t0 + $limit + 1200]], 'With auto-stop off, late times are kept as sent');

    unlink($path);
    @unlink($log);
}

function testMcpServer(): void {
    [$db, $path, $log, $auth, $tokens, $api] = apiTestEnv();
    $now = time();
    $db->pdo()->exec("INSERT INTO users (email,name,timezone,theme,created_at_utc) VALUES ('m@test','M','Europe/Berlin','system',$now)");
    $token = $tokens->create(1, 'mcp')['token'];
    $mcp = new App\Mcp\McpServer($api);
    $rpc = static function (array $message, ?string $bearer = 'TOKEN') use ($mcp, $token): array {
        return $mcp->handle('POST', json_encode($message), $bearer === 'TOKEN' ? $token : $bearer);
    };
    $call = static function (string $tool, array $args = []) use ($rpc): array {
        [, $body] = $rpc(['jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $args]]);
        return $body['result'];
    };

    [$status, $body, $headers] = $rpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-03-26']], null);
    assertTrue($status === 401 && isset($headers['WWW-Authenticate']) && $body['id'] === 1, 'MCP requires a bearer token');
    [$status] = $mcp->handle('GET', '', $token);
    assertTrue($status === 405, 'MCP GET is not allowed (no server stream)');
    [$status, $body] = $mcp->handle('POST', '{not json', $token);
    assertTrue($status === 400 && $body['error']['code'] === -32700, 'Malformed JSON is a parse error');

    [$status, $body] = $rpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-03-26', 'capabilities' => new stdClass(), 'clientInfo' => ['name' => 't', 'version' => '1']]]);
    assertTrue($status === 200 && $body['result']['protocolVersion'] === '2025-03-26' && isset($body['result']['capabilities']['tools']), 'initialize negotiates a supported version');
    [, $body] = $rpc(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'initialize', 'params' => ['protocolVersion' => '1999-01-01']]);
    assertTrue($body['result']['protocolVersion'] === App\Mcp\McpServer::PROTOCOL_VERSIONS[0], 'Unknown protocol version gets the newest supported one');
    [$status, $body] = $rpc(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']);
    assertTrue($status === 202 && $body === null, 'Notifications get 202 with no body');
    [, $body] = $rpc(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'nope']);
    assertTrue($body['error']['code'] === -32601, 'Unknown method is -32601');

    [, $body] = $rpc(['jsonrpc' => '2.0', 'id' => 4, 'method' => 'tools/list']);
    $names = array_column($body['result']['tools'], 'name');
    assertTrue(in_array('start_timer', $names, true) && in_array('get_report', $names, true) && count($names) === 12, 'tools/list lists the tools');
    $start = $body['result']['tools'][array_search('start_timer', $names, true)];
    assertTrue(str_starts_with($start['inputSchema']['properties']['started_at']['description'], 'When work started'), 'Tool schemas carry their own descriptions');
    assertTrue(json_encode($body['result']['tools'][0]['inputSchema']['properties']) === '{}', 'Empty schemas serialize as objects');

    $result = $call('start_timer', ['category_name' => 'Client work', 'task_name' => 'Landing page', 'started_at' => gmdate('Y-m-d\TH:i:s\Z', $now - 600)]);
    assertTrue($result['isError'] === false && $result['structuredContent']['running'] === true && $result['structuredContent']['entry']['task_name'] === 'Landing page', 'start_timer by names');
    assertTrue(json_decode($result['content'][0]['text'], true) === $result['structuredContent'], 'Text content mirrors structured content');
    $result = $call('stop_timer');
    assertTrue($result['isError'] === false && $result['structuredContent']['stopped']['task_name'] === 'Landing page', 'stop_timer');
    $result = $call('add_entry', ['category_name' => 'Admin', 'task_name' => 'Email', 'started_at' => '2026-01-05T09:00:00+01:00', 'ended_at' => '2026-01-05T09:30:00+01:00']);
    assertTrue($result['isError'] === false && $result['structuredContent']['entry']['duration_seconds'] === 1800, 'add_entry by names');
    $entryId = $result['structuredContent']['entry']['id'];
    $result = $call('edit_entry', ['entry_id' => $entryId, 'ended_at' => '2026-01-05T10:00:00+01:00']);
    assertTrue($result['structuredContent']['entry']['duration_seconds'] === 3600, 'edit_entry');
    $result = $call('list_entries', ['from' => '2026-01-05T00:00:00Z', 'to' => '2026-01-06T00:00:00Z']);
    assertTrue(count($result['structuredContent']['entries']) === 1, 'list_entries with a window');
    $result = $call('get_report', ['range' => '7d']);
    assertTrue($result['isError'] === false && $result['structuredContent']['timezone'] === 'Europe/Berlin', 'get_report');
    $result = $call('add_entry', ['task_id' => 99999, 'started_at' => '2026-01-05T09:00:00Z', 'ended_at' => '2026-01-05T10:00:00Z']);
    assertTrue($result['isError'] === true && $result['content'][0]['text'] !== '', 'API errors come back as tool errors');
    $result = $call('delete_entry', ['entry_id' => $entryId]);
    assertTrue($result['isError'] === false && $result['structuredContent'] === ['deleted' => true], 'delete_entry');
    [, $body] = $rpc(['jsonrpc' => '2.0', 'id' => 9, 'method' => 'tools/call', 'params' => ['name' => 'drop_tables']]);
    assertTrue($body['error']['code'] === -32602, 'Unknown tool is -32602');

    [$status, $body] = $rpc([['jsonrpc' => '2.0', 'id' => 10, 'method' => 'ping'], ['jsonrpc' => '2.0', 'method' => 'notifications/initialized']]);
    assertTrue($status === 200 && count($body) === 1 && $body[0]['id'] === 10, 'Batches answer requests and skip notifications');

    unlink($path);
    @unlink($log);
}

function testDashboardRecencyOrder(): void {
    [$db, $path] = setupDb();
    $pdo = $db->pdo();
    $now = time();
    $pdo->exec("INSERT INTO users (email,name,timezone,theme,created_at_utc) VALUES ('r@test','R','UTC','system',$now)");
    // Alphabetical order would be Alpha, Beta / a-task, b-task; usage says otherwise.
    $pdo->exec("INSERT INTO categories (user_id,name,created_at_utc) VALUES (1,'Alpha'," . ($now - 9000) . "),(1,'Beta'," . ($now - 9000) . ')');
    $pdo->exec("INSERT INTO tasks (user_id,category_id,name,created_at_utc) VALUES (1,1,'a-task'," . ($now - 9000) . "),(1,1,'b-task'," . ($now - 9000) . "),(1,2,'c-task'," . ($now - 9000) . ')');
    $entry = static fn(int $task, int $start) => $pdo->exec('INSERT INTO time_entries (user_id,task_id,started_at_utc,ended_at_utc,created_at_utc,updated_at_utc) VALUES (1,' . $task . ',' . $start . ',' . ($start + 60) . ",$now,$now)");
    $entry(1, $now - 5000); // Alpha / a-task, oldest
    $entry(3, $now - 4000); // Beta / c-task
    $entry(2, $now - 3000); // Alpha / b-task, newest

    $names = static fn(array $cats): array => array_map(static fn(array $c): string => $c['name'] . ':' . implode(',', array_column($c['tasks'], 'name')), $cats);

    $history = (new ReportService($db))->history(1, '24h', $now);
    assertTrue($names($history['categories']) === ['Alpha:b-task,a-task', 'Beta:c-task'], 'Dashboard history lists categories and tasks most recently used first');
    $report = (new ReportService($db))->report(1, 'UTC', '24h', '24h', gmdate('Y-m-d\TH:i', $now - 7200), null, $now);
    assertTrue($names($report['overall']['categories']) === ['Alpha:a-task,b-task', 'Beta:c-task'], 'Reports stay alphabetical');

    $work = new WorkService($db);
    assertTrue($names($work->categoriesWithTasks(1, true)) === ['Alpha:b-task,a-task', 'Beta:c-task'], 'categoriesWithTasks can order by recency');
    assertTrue($names($work->categoriesWithTasks(1)) === ['Alpha:a-task,b-task', 'Beta:c-task'], 'categoriesWithTasks defaults to name order');

    $entry(3, $now - 1000); // Beta becomes the latest
    $composer = $work->timerComposerOptions(1);
    assertTrue(array_column($composer['categories'], 'name') === ['Beta', 'Alpha'], 'Timer composer categories are most recently used first');
    assertTrue(array_column($composer['tasks'], 'name') === ['c-task', 'b-task', 'a-task'], 'Timer composer tasks are most recently used first');

    $pdo->exec("INSERT INTO categories (user_id,name,created_at_utc) VALUES (1,'Fresh',$now)");
    assertTrue(array_column($work->timerComposerOptions(1)['categories'], 'name')[0] === 'Fresh', 'A just-created, unused category sorts by its creation time');

    unlink($path);
}

function testVisitStats(): void {
    $stats = App\Services\VisitStatsService::class;
    $iphone = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1';
    $pixel = 'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36';
    $edge = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 Edg/131.0.0.0';
    foreach ([
        [$iphone, 'Mobile', 'iOS', 'Safari'],
        [$pixel, 'Mobile', 'Android', 'Chrome'],
        [str_replace(' Mobile', '', $pixel), 'Tablet', 'Android', 'Chrome'],
        [$edge, 'Desktop', 'Windows', 'Edge'],
        ['Mozilla/5.0 (X11; Linux x86_64; rv:133.0) Gecko/20100101 Firefox/133.0', 'Desktop', 'Linux', 'Firefox'],
        ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Safari/605.1.15', 'Desktop', 'macOS', 'Safari'],
    ] as [$ua, $device, $platform, $browser]) {
        assertTrue($stats::classify($ua) === ['device' => $device, 'platform' => $platform, 'browser' => $browser], "User agent is classified as $device/$platform/$browser");
        assertTrue(!$stats::isBot($ua), "$browser on $platform is not a bot");
    }
    foreach (['', 'curl/8.9', 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)', 'Mozilla/5.0 (compatible; ClaudeBot/1.0)', 'facebookexternalhit/1.1', 'Some_bot_1'] as $ua) {
        assertTrue($stats::isBot($ua), 'Bot is recognised: ' . $ua);
    }
    assertTrue(!$stats::isBot('Mozilla/5.0 (Linux; Android 11; CUBOT NOTE 20) Chrome/131.0.0.0 Mobile Safari/537.36') && !$stats::isBot('Mozilla/5.0 (Linux; Android 11; CUBOT_X30; wv) Chrome/131.0.0.0 Mobile'), 'CUBOT phones are not bots');

    assertTrue($stats::country(['HTTP_CF_IPCOUNTRY' => 'ca']) === 'CA', 'Country comes from the Cloudflare header');
    assertTrue($stats::country(['GEOIP_COUNTRY_CODE' => 'US', 'HTTP_CF_IPCOUNTRY' => 'CA']) === 'US', 'A server-side GeoIP module wins over the header');
    foreach ([[], ['HTTP_CF_IPCOUNTRY' => 'XX'], ['HTTP_CF_IPCOUNTRY' => 'T1'], ['HTTP_CF_IPCOUNTRY' => '<script>']] as $server) {
        assertTrue($stats::country($server) === 'Unknown', 'Missing or odd country codes are Unknown');
    }
    foreach (['/', '/blog', '/blog/a-post', '/auth/register'] as $path) {
        assertTrue($stats::page($path) === $path, $path . ' is counted');
    }
    foreach (['/admin', '/settings', '/blog/feed.xml', '/robots.txt', '/api/v1/me', "/blog/x\n"] as $path) {
        assertTrue($stats::page($path) === null, $path . ' is not counted');
    }

    [$db, $tmp] = setupDb();
    $visits = new $stats($db);
    $now = gmmktime(12, 0, 0, 12, 9, 2026);
    $phone = ['HTTP_USER_AGENT' => $iphone, 'HTTP_CF_IPCOUNTRY' => 'CA', 'REMOTE_ADDR' => '203.0.113.7'];
    assertTrue($visits->record('/', $phone, true, $now) && $visits->record('/blog', $phone, false, $now), 'Page views are counted');
    $visits->record('/', ['HTTP_USER_AGENT' => $edge], true, $now);
    $visits->record('/', ['HTTP_USER_AGENT' => $edge], true, $now - 86400);
    assertTrue($visits->record('/', ['HTTP_USER_AGENT' => 'curl/8.9'], true, $now) === false, 'Bots are not counted');
    assertTrue($visits->record('/nope', $phone, true, $now) === false, 'Unknown pages are not counted');

    $today = $visits->summary('2026-12-09', '2026-12-09');
    assertTrue($today['visits'] === 2 && $today['views'] === 3, 'Visits and page views are counted separately');
    assertTrue($today['breakdowns']['page'][0] === ['value' => '/', 'total' => 2], 'Pages are sorted by views');
    assertTrue($today['breakdowns']['country'] === [['value' => 'CA', 'total' => 1], ['value' => 'Unknown', 'total' => 1]], 'Countries are counted per visit');
    $twoDays = $visits->summary('2026-12-08', '2026-12-09');
    assertTrue($twoDays['visits'] === 3 && $twoDays['breakdowns']['platform'][0] === ['value' => 'Windows', 'total' => 2], 'Days add up over a range, biggest first');
    assertTrue($visits->summary('2020-01-01', '2020-01-02')['visits'] === 0, 'An empty range has no visits');
    $dump = json_encode($db->pdo()->query('SELECT * FROM visit_stats')->fetchAll());
    assertTrue(!str_contains($dump, '203.0.113.7') && !str_contains($dump, 'Mozilla'), 'IP address and user agent are not stored');

    @unlink($tmp);
}

function testAdminStats(): void {
    $admin = App\Services\AdminStatsService::class;
    assertTrue($admin::isAdmin(['email' => 'boss@test'], [' Boss@Test ']), 'A listed email is an admin, whatever its case');
    assertTrue(!$admin::isAdmin(['email' => 'user@test'], ['boss@test']), 'Other accounts are not admins');
    assertTrue(!$admin::isAdmin(['email' => 'user@test'], []) && !$admin::isAdmin(null, ['']), 'With no admins listed, nobody is an admin');
    assertTrue($admin::normalizeRange('7') === 7 && $admin::normalizeRange('5000') === 30 && $admin::normalizeRange(['x']) === 30, 'Unknown ranges fall back to 30 days');

    [$db, $tmp] = setupDb();
    $pdo = $db->pdo();
    $now = gmmktime(12, 0, 0, 12, 9, 2026); // a Wednesday
    $day = 86400;
    $user = $pdo->prepare('INSERT INTO users (email, name, created_at_utc) VALUES (?, ?, ?)');
    $user->execute(['old@test', 'Old', $now - 200 * $day]);
    $user->execute(['new@test', 'New', $now - 1 * $day]);
    $user->execute(['idle@test', 'Idle', $now - 2 * $day]);
    foreach ([1, 2] as $id) {
        $pdo->exec("INSERT INTO categories (id, user_id, name, created_at_utc) VALUES ($id, $id, 'C', 0)");
        $pdo->exec("INSERT INTO tasks (id, user_id, category_id, name, created_at_utc) VALUES ($id, $id, $id, 'T', 0)");
    }
    $entry = $pdo->prepare('INSERT INTO time_entries (user_id, task_id, started_at_utc, ended_at_utc, created_at_utc, updated_at_utc) VALUES (?, ?, ?, ?, 0, 0)');
    $entry->execute([1, 1, $now - 60 * $day, $now - 60 * $day + 7200]);
    $entry->execute([1, 1, $now - 10 * $day, $now - 10 * $day + 3600]);
    $entry->execute([2, 2, $now - 1800, null]);

    $stats = (new $admin($db, new App\Services\VisitStatsService($db)))->overview(7, $now);
    assertTrue($stats['totals'] === ['users' => 3, 'seconds' => 7200 + 3600 + 1800, 'running' => 1], 'All-time totals cover every account');
    assertTrue($stats['period'] === ['signups' => 2, 'activated' => 1, 'active' => 1, 'seconds' => 1800], 'Period totals cover the last 7 days');
    assertTrue(count($stats['weeks']) === 8 && gmdate('D Y-m-d', $stats['weeks'][0]['start_utc']) === 'Mon 2026-12-07', 'Weeks start on Monday, newest first');
    assertTrue($stats['weeks'][0]['signups'] === 2 && $stats['weeks'][0]['active'] === 1, 'The current week is counted');
    assertTrue($stats['weeks'][1]['active'] === 0 && $stats['weeks'][2]['active'] === 1 && $stats['weeks'][2]['seconds'] === 3600, 'Earlier weeks are counted on their own');
    assertTrue(!str_contains(json_encode($stats), '@test'), 'No account details in the stats');

    // A timer someone walked away from counts up to its auto-stop, not up to now.
    $prefs = new App\Services\PreferenceService($db);
    $overview = static fn(int $at): array => (new $admin($db, new App\Services\VisitStatsService($db)))->overview(30, $at);
    $before = $overview($now)['totals']['seconds'] - 1800;
    $later = $overview($now + 20 * $day);
    assertTrue($later['totals']['seconds'] === $before + 4 * 3600 && $later['totals']['running'] === 0, 'An abandoned timer stops counting after the default 4 hours');
    $prefs->setHistoryRange(2, '7d');
    assertTrue($overview($now + 20 * $day)['totals']['seconds'] === $before + 4 * 3600, 'Saved preferences without an auto-stop still use the default');
    $prefs->setAutoStopMinutes(2, 60);
    assertTrue($overview($now + 20 * $day)['totals']['seconds'] === $before + 3600, 'The user\'s own auto-stop is used');
    assertTrue($overview($now + 1799)['totals']['running'] === 1 && $overview($now + 1800)['totals']['running'] === 0, 'A timer is running until its auto-stop');
    $list = (new $admin($db, new App\Services\VisitStatsService($db)))->users(1, $now + 20 * $day);
    assertTrue(array_column($list['users'], 'email') === ['new@test', 'idle@test', 'old@test'] && $list['total'] === 3 && $list['pages'] === 1, 'Users are listed newest first');
    assertTrue(array_column($list['users'], 'seconds') === [3600, 0, 10800], 'Hours per user respect auto-stop too');
    assertTrue(array_column($list['users'], 'last_tracked_utc') === [$now - 1800, null, $now - 10 * $day], 'A user who never tracked time has no last day');
    $service = new $admin($db, new App\Services\VisitStatsService($db));
    $second = $service->users(2, $now, 2);
    assertTrue(array_column($second['users'], 'email') === ['old@test'] && $second['pages'] === 2, 'The list is paged');
    assertTrue($service->users(99, $now, 2)['page'] === 2 && $service->users(-5, $now, 2)['page'] === 1, 'Pages outside the list are clamped');
    $prefs->setAutoStopMinutes(2, 0);
    $never = $overview($now + 20 * $day);
    assertTrue($never['totals']['seconds'] === $before + 1800 + 20 * $day && $never['totals']['running'] === 1, 'With auto-stop off, the timer keeps counting');

    @unlink($tmp);
}

function testConfigMerge(): void {
    $default = ['admin' => ['emails' => ['a@test', 'b@test']], 'mail' => ['transport' => 'mail', 'from_name' => 'X'], 'empty' => ['list' => []]];
    $merge = App\Config::merge(...);
    assertTrue($merge($default, ['admin' => ['emails' => ['c@test']]])['admin']['emails'] === ['c@test'], 'A local list replaces the default list');
    assertTrue($merge($default, ['admin' => ['emails' => []]])['admin']['emails'] === [], 'A local list can be emptied');
    assertTrue($merge($default, ['empty' => ['list' => ['x']]])['empty']['list'] === ['x'], 'An empty default list can be filled');
    assertTrue($merge($default, ['mail' => ['transport' => 'log']])['mail'] === ['transport' => 'log', 'from_name' => 'X'], 'Named settings are merged key by key');
    assertTrue($merge($default, ['mail' => []]) === $default, 'An empty section changes nothing');
    assertTrue($merge($default, ['new' => ['k' => 1]])['new'] === ['k' => 1], 'New settings are added');
}

function testNewsSubscriptions(): void {
    [$db, $tmp] = setupDb();
    $pdo = $db->pdo();
    foreach (['a@test' => 'Ann', 'b@test' => '=HYPERLINK("x")', 'c@test' => 'Cy'] as $email => $name) {
        $pdo->prepare('INSERT INTO users (email, name, created_at_utc) VALUES (?, ?, 0)')->execute([$email, $name]);
    }
    $news = new App\Services\NewsService($db);
    assertTrue(!$news->isSubscribed(1) && $news->subscribers() === [], 'Nobody is subscribed to begin with');
    assertTrue(!$news->hasAnswered(1) && !$news->hasAnswered(3), 'Nobody has answered to begin with');
    $news->markAnswered(3, 100);
    $news->markAnswered(3, 200);
    assertTrue($news->hasAnswered(3) && !$news->isSubscribed(3) && !$news->hasAnswered(1), 'A no is remembered, for that user only');

    $news->subscribe(1, 'signup', 'News?', 1000);
    $news->subscribe(1, 'settings', 'Other wording', 2000);
    $row = $pdo->query('SELECT * FROM news_subscriptions WHERE user_id = 1')->fetch();
    assertTrue($news->isSubscribed(1) && (int) $row['consented_at_utc'] === 1000 && $row['consent_source'] === 'signup' && $row['consent_text'] === 'News?', 'The original consent is kept');
    assertTrue($news->userIdForToken($row['token']) === 1, 'The token finds its account');
    foreach ([null, '', ['x'], str_repeat('0', 40), $row['token'] . "\n", strtoupper($row['token']) . 'x'] as $bad) {
        assertTrue($news->userIdForToken($bad) === null, 'Other tokens find nothing');
    }

    $news->unsubscribe(1, 3000);
    $news->unsubscribe(1, 4000);
    $after = $pdo->query('SELECT * FROM news_subscriptions WHERE user_id = 1')->fetch();
    assertTrue(!$news->isSubscribed(1) && (int) $after['unsubscribed_at_utc'] === 3000 && $news->subscribers() === [], 'Unsubscribing is recorded once');
    assertTrue($news->userIdForToken($row['token']) === 1, 'The link still works after unsubscribing');
    $news->subscribe(1, 'settings', 'News again?', 5000);
    $again = $pdo->query('SELECT * FROM news_subscriptions WHERE user_id = 1')->fetch();
    assertTrue($again['token'] === $row['token'] && (int) $again['consented_at_utc'] === 5000 && $again['unsubscribed_at_utc'] === null, 'Subscribing again is a new consent with the same link');

    $news->subscribe(2, 'settings', 'News?', 6000);
    $lines = explode("\n", trim($news->csv(static fn(string $token): string => 'https://example.com/unsubscribe?t=' . $token)));
    assertTrue(count($lines) === 3 && $lines[0] === 'email,name,consented_at,unsubscribe_url', 'The export lists subscribers only');
    assertTrue($lines[1] === 'a@test,Ann,1970-01-01T01:23:20Z,https://example.com/unsubscribe?t=' . $row['token'], 'Each subscriber has their own link');
    assertTrue(str_contains($lines[2], '"\'=HYPERLINK'), 'Names that look like formulas are defused');

    $pdo->exec("UPDATE users SET email = '+b@test' WHERE id = 2");
    assertTrue(str_contains($news->csv(static fn(string $token): string => ''), "\n+b@test,"), 'Addresses are exported unchanged');

    @unlink($tmp);
}

/** Whole requests through Application: who can open /admin, and what counts as a visit. */
function testHttpRequests(): void {
    [$db, $tmp] = setupDb();
    $pdo = $db->pdo();
    $sessions = sys_get_temp_dir() . '/hourflint_sessions_' . bin2hex(random_bytes(5));
    mkdir($sessions);
    foreach (['boss@test', 'user@test'] as $email) {
        $pdo->prepare('INSERT INTO users (email, name, created_at_utc) VALUES (?, ?, ?)')->execute([$email, 'N', time()]);
    }
    $csrf = str_repeat('a', 64);
    $session = static function (?int $userId) use ($sessions, $csrf): string {
        $id = bin2hex(random_bytes(16));
        $data = '_csrf_token|' . serialize($csrf) . ($userId === null ? '' : 'user_id|' . serialize($userId) . 'session_version|' . serialize(0));
        file_put_contents($sessions . '/sess_' . $id, $data);
        return $id;
    };

    $command = [PHP_BINARY, '-d', 'display_startup_errors=0', '-d', 'log_errors=0', '-d', 'extension_dir=' . ini_get('extension_dir')];
    foreach (['pdo_sqlite', 'mbstring', 'openssl'] as $extension) {
        // Pass on extensions this run may have loaded with -d. Loading one twice is harmless.
        array_push($command, '-d', 'extension=' . $extension);
    }
    $command[] = __DIR__ . '/request.php';
    $send = static function (string $method, string $path, string $sessionId, array $post = [], array $config = [], array $server = []) use ($command, $tmp, $sessions): array {
        $process = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        fwrite($pipes[0], json_encode([
            'config' => $config + [
                'admin' => ['emails' => ['boss@test']],
                'db' => ['path' => $tmp],
                'session' => ['save_path' => $sessions],
                'mail' => ['log_path' => $sessions . '/mail.log'],
            ],
            'method' => $method, 'path' => $path, 'session' => $sessionId, 'post' => $post, 'server' => $server,
        ]));
        fclose($pipes[0]);
        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        $result = json_decode($output, true);
        assertTrue(is_array($result), "$method $path answers: $output $errors");
        return $result;
    };
    $today = gmdate('Y-m-d');
    $counted = static function () use ($db, $today): array {
        $summary = (new App\Services\VisitStatsService($db))->summary($today, gmdate('Y-m-d'));
        return [$summary['visits'], $summary['views']];
    };

    // Who can open /admin.
    $boss = $session(1);
    $user = $session(2);
    $page = $send('GET', '/admin?days=7', $boss);
    assertTrue($page['status'] === 200 && str_contains($page['body'], 'Total users') && str_contains($page['body'], '>Admin</a>'), 'A listed admin can open /admin');
    $page = $send('GET', '/admin', $user);
    assertTrue($page['status'] === 404 && !str_contains($page['body'], 'Total users') && !str_contains($page['body'], '>Admin</a>'), 'Other users get a 404 and no Admin link');
    $page = $send('GET', '/admin', $session(null));
    assertTrue($page['status'] === 302 && !str_contains($page['body'], 'Total users'), 'Signed-out visitors are sent to sign in');
    $page = $send('GET', '/admin', $boss, [], ['admin' => ['emails' => []], 'db' => ['path' => $tmp], 'session' => ['save_path' => $sessions]]);
    assertTrue($page['status'] === 404, 'With no admins listed, /admin is a 404 for everyone');
    $pdo->exec("UPDATE users SET name = '<b>Bold</b>' WHERE id = 2");
    $page = $send('GET', '/admin/users', $boss);
    assertTrue($page['status'] === 200 && str_contains($page['body'], 'user@test') && str_contains($page['body'], '&lt;b&gt;Bold') && !str_contains($page['body'], '<b>Bold'), 'An admin sees the users, with names escaped');
    assertTrue(str_contains($page['body'], 'data-user-list'), 'The list is marked for the popup');
    $page = $send('GET', '/admin', $boss);
    assertTrue(str_contains($page['body'], 'data-users-open') && !str_contains($page['body'], 'user@test'), 'The admin page itself loads no users');
    $page = $send('GET', '/admin/users', $user);
    assertTrue($page['status'] === 404 && !str_contains($page['body'], 'boss@test'), 'Other users cannot see the user list');
    $page = $send('GET', '/admin/users', $session(null));
    assertTrue($page['status'] === 302 && !str_contains($page['body'], 'boss@test'), 'Signed-out visitors cannot see the user list');

    // Reports page filters. Tasks 1 and 2 are in category 1, task 3 is in category 2.
    $now = time();
    $pdo->exec("INSERT INTO categories (id,user_id,name,created_at_utc) VALUES (1,1,'Build',$now), (2,1,'Admin',$now), (3,2,'Private',$now)");
    $pdo->exec("INSERT INTO tasks (id,user_id,category_id,name,created_at_utc) VALUES (1,1,1,'Code',$now), (2,1,1,'Review',$now), (3,1,2,'Email',$now)");
    foreach ([1 => 3600, 2 => 7200, 3 => 10800] as $task => $length) {
        $start = $now - 2 * 86400;
        $pdo->exec("INSERT INTO time_entries (user_id,task_id,started_at_utc,ended_at_utc,created_at_utc,updated_at_utc) VALUES (1,$task,$start," . ($start + $length) . ",$now,$now)");
    }
    // [report total, map total, selected category, selected task]
    $filtered = static function (string $query) use ($send, $boss): array {
        $page = $send('GET', '/reports' . $query, $boss);
        assertTrue($page['status'] === 200, "/reports$query opens");
        $selected = static function (string $name) use ($page): string {
            preg_match('#<select name="' . $name . '".*?</select>#s', $page['body'], $select);
            return preg_match('#value="(\d+)" selected#', $select[0], $m) ? $m[1] : '';
        };
        preg_match('#data-report-total><strong>([^<]+)#', $page['body'], $total);
        preg_match('#<span>([^<]+) tracked on#', $page['body'], $map);
        return [$total[1], $map[1], $selected('category_id'), $selected('task_id')];
    };
    assertTrue($filtered('') === ['6h 00m', '6h 00m', '', ''], 'Reports show everything without filters');
    assertTrue($filtered('?category_id=1') === ['3h 00m', '3h 00m', '1', ''], 'The category filters the report and the map');
    assertTrue($filtered('?category_id=1&task_id=2') === ['2h 00m', '2h 00m', '1', '2'], 'The task filters the report and the map');
    assertTrue($filtered('?category_id=1&task_id=3') === ['3h 00m', '3h 00m', '1', ''], 'A task from another category is dropped');
    assertTrue($filtered('?category_id=3&task_id=99') === ['6h 00m', '6h 00m', '', ''], 'Unknown tasks and other users\' categories are ignored');
    $year = (string) ((int) gmdate('Y') - 1);
    $page = $send('GET', '/reports?category_id=1&activity=' . $year, $boss);
    assertTrue((bool) preg_match('#href="([^"]+)" data-activity-period="' . $year . '" aria-current#', $page['body'], $m), 'The chosen activity year is marked');
    assertTrue(str_contains($m[1], 'category_id=1') && !str_contains($m[1], 'start='), 'Period links keep the filters and leave a default start out');
    $pdo->exec('DELETE FROM time_entries');
    $pdo->exec('DELETE FROM tasks');
    $pdo->exec('DELETE FROM categories');

    // News by email: opt in at sign-up and in Settings, opt out by link.
    $base = ['admin' => ['emails' => ['boss@test']], 'db' => ['path' => $tmp], 'session' => ['save_path' => $sessions], 'mail' => ['transport' => 'log', 'log_path' => $sessions . '/mail.log']];
    $newsOn = $base + ['news' => ['enabled' => true, 'label' => 'Email me <news>.', 'sender' => 'Acme']];
    $news = new App\Services\NewsService($db);
    // What the forms send along to say which wording they showed.
    $offerId = static function (array $config) use ($send, $session): string {
        preg_match('/name="news_offer" value="([0-9a-f]+)"/', $send('GET', '/auth/register', $session(null), [], $config)['body'], $m);
        return $m[1] ?? '';
    };
    $shown = ['news_offer' => $offerId($newsOn)];
    $register = static function (string $email, array $fields, bool $resend, array $config, array $again = []) use ($send, $session, $csrf, $sessions, $pdo): int {
        $id = $session(null);
        $send('POST', '/auth/register', $id, ['_csrf' => $csrf, 'name' => 'N', 'email' => $email] + $fields, $config);
        if ($resend) {
            $pdo->exec('UPDATE otp_challenges SET resend_available_at_utc = 0');
            $send('POST', '/auth/register', $id, ['_csrf' => $csrf, 'name' => 'N', 'email' => $email, 'resend' => '1'], $config);
        }
        if ($again !== []) {
            // Back to the form, within the wait for another code.
            $send('POST', '/auth/register', $id, ['_csrf' => $csrf, 'name' => 'N', 'email' => $email] + $again, $config);
        }
        preg_match_all('/one-time code is: (\d{6})/', (string) file_get_contents($sessions . '/mail.log'), $codes);
        $send('POST', '/auth/register/verify', $id, ['_csrf' => $csrf, 'code' => (string) end($codes[1])], $config);
        $stmt = $pdo->prepare('SELECT id FROM users WHERE email = ?');
        $stmt->execute([$email]);
        $userId = (int) $stmt->fetchColumn();
        assertTrue($userId > 0, $email . ' is registered');
        return $userId;
    };
    $page = $send('GET', '/auth/register', $session(null), [], $newsOn);
    assertTrue(str_contains($page['body'], 'name="news" value="1">') && str_contains($page['body'], 'Email me &lt;news&gt;.') && str_contains($page['body'], 'Sent by Acme.'), 'Sign-up offers news, unticked');
    assertTrue(!str_contains($send('GET', '/auth/register', $session(null), [], $base)['body'], 'name="news"'), 'News is not offered unless turned on');
    assertTrue(!str_contains($send('GET', '/auth/login', $session(null), [], $newsOn)['body'], 'name="news"'), 'Signing in does not ask');
    assertTrue(!$news->isSubscribed($register('no@example.test', $shown, false, $newsOn)), 'Leaving the box empty means no');
    assertTrue(!$news->isSubscribed($register('off@example.test', ['news' => '1'], false, $base)), 'Nobody is subscribed while news is turned off');
    $yes = $register('yes@example.test', ['news' => '1'] + $shown, true, $newsOn);
    assertTrue($news->isSubscribed($yes), 'Ticking the box subscribes, also after asking for a new code');
    $row = $pdo->query('SELECT * FROM news_subscriptions WHERE user_id = ' . $yes)->fetch();
    assertTrue($row['consent_source'] === 'signup' && str_starts_with($row['consent_text'], 'Email me <news>. Sent by Acme.'), 'The wording is recorded');

    assertTrue(!$news->isSubscribed($register('changed@example.test', ['news' => '1'] + $shown, false, $newsOn, $shown)), 'Unticking the box counts, even while waiting for another code');
    assertTrue($news->isSubscribed($register('changed2@example.test', $shown, false, $newsOn, ['news' => '1'] + $shown)), 'So does ticking it');
    $unasked = $register('unasked@example.test', [], false, $newsOn);
    assertTrue(!$news->hasAnswered($unasked), 'Someone whose sign-up form had no box has not answered');
    $news->unsubscribe($news->userIdForToken($pdo->query("SELECT token FROM news_subscriptions n JOIN users u ON u.id = n.user_id WHERE u.email = 'changed2@example.test'")->fetchColumn()));

    $link = '/unsubscribe?t=' . $row['token'];
    $page = $send('GET', $link, $session(null), [], $base);
    assertTrue($page['status'] === 200 && str_contains($page['body'], 'Stop news emails?') && $news->isSubscribed($yes), 'Opening the link only asks');
    $page = $send('POST', $link, $session(null), ['List-Unsubscribe' => 'One-Click'], $base);
    assertTrue($page['status'] === 200 && str_contains($page['body'], 'unsubscribed') && !$news->isSubscribed($yes), 'The button unsubscribes without signing in, even with news turned off');
    assertTrue(str_contains($send('GET', $link, $session(null))['body'], 'unsubscribed'), 'Opening the link again says so');
    assertTrue(!str_contains($page['body'], 'Changed your mind?') && str_contains($send('GET', $link, $session(null), [], $newsOn)['body'], 'Changed your mind?'), 'Settings is only suggested while news is turned on');
    foreach (['/unsubscribe', '/unsubscribe?t=nope', '/unsubscribe?t[]=x'] as $path) {
        assertTrue($send('POST', $path, $session(null))['status'] === 404, 'An unknown link is a 404');
    }

    // The dashboard asks accounts that were never asked, once.
    $prompt = 'Yes, email me';
    $signedIn = static fn(string $email): string => $session((int) $pdo->query("SELECT id FROM users WHERE email = '$email'")->fetchColumn());
    assertTrue(!str_contains($send('GET', '/', $signedIn('no@example.test'), [], $newsOn)['body'], $prompt), 'Someone who left the box empty at sign-up is not asked again');
    assertTrue(!str_contains($send('GET', '/', $signedIn('yes@example.test'), [], $newsOn)['body'], $prompt), 'Someone who unsubscribed is not asked again');
    $never = $signedIn('off@example.test');
    assertTrue(!str_contains($send('GET', '/', $never, [], $base)['body'], $prompt), 'Nobody is asked while news is turned off');
    assertTrue(str_contains($send('GET', '/', $never, [], $newsOn)['body'], $prompt), 'An account from before news was turned on is asked');
    $yesOld = ['_csrf' => $csrf, 'from' => 'dashboard', 'news' => '1'] + $shown;
    $neverId = (int) $pdo->query("SELECT id FROM users WHERE email = 'off@example.test'")->fetchColumn();
    $newWording = array_replace_recursive($newsOn, ['news' => ['label' => 'Email me partner offers.']]);
    $send('POST', '/settings/news', $never, $yesOld, $newWording);
    assertTrue(!$news->isSubscribed($neverId) && !$news->hasAnswered($neverId), 'A yes to old wording is not a yes to the new one');
    assertTrue(str_contains($send('GET', '/', $never, [], $newWording)['body'], 'This text has changed.'), 'They are asked to choose again');
    $send('POST', '/settings/news', $never, $yesOld, $base);
    assertTrue(!$news->isSubscribed($neverId) && !$news->hasAnswered($neverId), 'A yes after news is turned off is not recorded as an answer');
    $send('GET', '/', $never, [], $base); // shows the message
    $send('POST', '/settings/news', $never, ['_csrf' => $csrf, 'from' => 'dashboard', 'news' => ''] + $shown, $newsOn);
    $page = $send('GET', '/', $never, [], $newsOn);
    assertTrue(!str_contains($page['body'], $prompt) && str_contains($page['body'], 'You will not get news by email. You can change this in Settings.'), 'After a no, the prompt is gone');
    assertTrue(str_contains($send('GET', '/', $boss, [], $newsOn)['body'], $prompt), 'Others are still asked');
    $send('POST', '/settings/news', $boss, $yesOld, $newsOn);
    assertTrue($news->isSubscribed(1) && $pdo->query('SELECT consent_source FROM news_subscriptions WHERE user_id = 1')->fetchColumn() === 'dashboard', 'A yes on the dashboard subscribes');
    assertTrue(!str_contains($send('GET', '/', $boss, [], $newsOn)['body'], $prompt), 'After a yes, the prompt is gone');
    $news->unsubscribe(1);

    $page = $send('GET', '/settings', $user, [], $newsOn);
    assertTrue(str_contains($page['body'], 'id="news"') && !preg_match('/name="news"[^>]*checked/', $page['body']), 'An existing user is not subscribed, and can be in Settings');
    assertTrue(!str_contains($send('GET', '/settings', $user, [], $base)['body'], 'id="news"'), 'Settings hides news when it is turned off');
    $send('POST', '/settings/news', $user, ['news' => '1'] + $shown, $newsOn);
    assertTrue(!$news->isSubscribed(2), 'Settings needs the CSRF token');
    $send('POST', '/settings/news', $user, ['_csrf' => $csrf, 'news' => '1'] + $shown, $newsOn);
    assertTrue($news->isSubscribed(2), 'Settings can subscribe');
    $send('POST', '/settings/news', $user, ['_csrf' => $csrf, 'news' => '1'], $base);
    assertTrue($news->isSubscribed(2), 'Saving with the box still ticked keeps a subscription');
    $page = $send('GET', '/admin/news.csv', $boss, [], $base + ['app' => ['base_url' => 'https://example.com/']]);
    assertTrue($page['status'] === 200 && substr_count($page['body'], '@test') === 1 && str_contains($page['body'], 'https://example.com/unsubscribe?t='), 'An admin can export the subscribers');
    $page = $send('GET', '/admin/news.csv', $user);
    assertTrue($page['status'] === 404 && !str_contains($page['body'], 'unsubscribe?t='), 'Other users cannot');
    assertTrue(str_contains($send('GET', '/settings', $user, [], $base)['body'], 'id="news"'), 'A subscriber still sees the choice when news is turned off');
    $send('POST', '/settings/news', $user, ['_csrf' => $csrf], $base);
    assertTrue(!$news->isSubscribed(2), 'Settings can unsubscribe');
    $pdo->exec('DELETE FROM visit_stats'); // the sign-up pages above were counted

    // What counts as a visit.
    assertTrue($counted() === [0, 0], 'Signed-in and redirected requests are not counted');
    $visitor = $session(null);
    assertTrue($send('GET', '/blog', $visitor)['status'] === 200 && $counted() === [1, 1], 'A signed-out page view is counted');
    $send('GET', '/', $visitor);
    assertTrue($counted() === [1, 2], 'A second page in the same session is a view, not a visit');
    $send('GET', '/blog/no-such-post', $visitor);
    $send('HEAD', '/blog', $visitor);
    $send('GET', '/blog', $session(null), [], [], ['HTTP_USER_AGENT' => 'curl/8.9']);
    $send('GET', '/blog', $session(null), [], [], ['HTTP_SEC_PURPOSE' => 'prefetch']);
    $send('GET', '/blog', $user);
    assertTrue($counted() === [1, 2], 'Missing pages, HEAD, bots, prefetches and signed-in users are not counted');

    // Signing out lands on a counted page, but is not a new visit.
    $page = $send('POST', '/logout', $user, ['_csrf' => $csrf]);
    assertTrue($page['status'] === 302 && $page['session'] !== $user, 'Signing out replaces the session');
    assertTrue(!is_file($sessions . '/sess_' . $user), 'The old session is gone');
    assertTrue($send('GET', '/settings', $page['session'])['status'] === 302, 'The new session is signed out');
    $send('GET', '/auth/login', $page['session']);
    assertTrue($counted() === [1, 3], 'Signing out does not count as a new visit');

    // A busy database costs a count, not the page.
    $pdo->exec('BEGIN IMMEDIATE');
    $started = microtime(true);
    $page = $send('GET', '/blog', $session(null));
    $seconds = microtime(true) - $started;
    $pdo->exec('ROLLBACK');
    assertTrue($page['status'] === 200 && $seconds < 10 && $counted() === [1, 3], 'A locked database does not hold up the page');

    array_map('unlink', glob($sessions . '/*') ?: []);
    @rmdir($sessions);
    @unlink($tmp);
}

function testLlmsText(): void {
    $posts = (new App\Blog\BlogRepository(dirname(__DIR__) . '/content/blog'))->all();
    $llms = new App\Site\LlmsText($posts, static fn(string $p): string => 'https://example.com' . $p);

    $index = $llms->index();
    assertTrue(str_starts_with($index, "# Hourflint\n\n> "), 'llms.txt starts with an H1 and a blockquote summary');
    assertTrue(str_contains($index, '](https://example.com/llms-full.txt)'), 'llms.txt links the full version');
    foreach ($posts as $post) {
        assertTrue(str_contains($index, '](https://example.com/blog/' . $post['slug'] . ')'), 'llms.txt lists every published post');
    }

    $full = $llms->full();
    assertTrue(str_contains($full, '### ' . App\Site\SiteContent::faq()[0]['q']), 'llms-full.txt includes the FAQ');
    assertTrue(!preg_match('/^## (What you can do with it|What you need)$/m', $full), 'Post headings are demoted below the post title');
    assertTrue(str_contains($full, '#### What you need'), 'Post sections keep their text, as H4');

    $empty = (new App\Site\LlmsText([], static fn(string $p): string => $p))->index();
    assertTrue(!str_contains($empty, '## Blog'), 'No Blog section without posts');
}

testDashboardRecencyOrder();
testReviewFixes();
testMailerConfigurationCheck();
testCsrfTokenSurvivesSessionLoss();
testIsUnderBasePath();
testOtpAndMail();
testOtpExpiryAndMaxAttempts();
testResumeTask();
testOtpThrottleAndLoginFlow();
testDemoLogin();
testRememberMeTokenLifecycle();
testLogoutOtherDevicesInvalidatesTokensAndVersion();
testRememberTokenExpiry();
testOwnershipCascadeAndTimerIndex();
testReportClipping();
testManualEntryValidation();
testNoCaseUniquenessAndResolveOrCreateStart();
testCategoryScopedDuplicateTaskNames();
testLocalTimeDisplayHelpers();
testUrlBasePathHelpers();
testAppRootResolver();
testDashboardTimerBaselineRendering();
testDashboardHistoryTreeRendering();
testViewStatePaths();
testSettingsGridRowsAndRename();
testActivity();
testApiTokenLifecycle();
testApiTokenManagement();
testApiFlow();
testApiBrowserSessionHistoryAndPreferences();
testMarkdownRendering();
testBlogRepository();
testTimerTimestampsInWorkService();
testPreferencesTrimAndAutoStop();
testLateTimerRequestsAndAutoStop();
testMcpServer();
testVisitStats();
testAdminStats();
testConfigMerge();
testNewsSubscriptions();
testHttpRequests();
testLlmsText();
testAccountDeletion();

echo "All tests passed\n";
