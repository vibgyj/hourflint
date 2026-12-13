<?php

declare(strict_types=1);

namespace App;

use App\Api\ApiController;
use App\Blog\BlogRepository;
use App\Mail\Mailer;
use App\Services\AdminStatsService;
use App\Services\ApiTokenService;
use App\Services\AuthService;
use App\Services\NewsService;
use App\Services\PreferenceService;
use App\Services\ReportService;
use App\Services\VisitStatsService;
use App\Services\WorkService;
use App\Site\LlmsText;
use App\Site\SiteContent;

final class Application
{
    private Csrf $csrf;
    private Session $session;
    private AuthService $auth;
    private WorkService $work;
    private ReportService $reports;
    private ApiTokenService $apiTokens;
    private PreferenceService $prefs;
    private VisitStatsService $visits;
    private NewsService $news;
    private BlogRepository $blog;
    private string $basePath;
    private string $rememberCookieName;
    private bool $currentUserResolved = false;
    private ?array $currentUserCache = null;

    public function __construct(
        private readonly array $config,
        private readonly Database $database,
        Mailer $mailer,
        private readonly string $root
    ) {
        $this->csrf = new Csrf(
            $config['security']['csrf_key'],
            (string) ($config['session']['csrf_cookie'] ?? 'hourflint_csrf'),
            (int) ($config['security']['remember_me_ttl_seconds'] ?? 30 * 24 * 3600)
        );
        $this->session = new Session(
            $config['session']['name'] ?? 'hourflint_session',
            $config['session']['save_path'] ?? null,
            (int) ($config['session']['idle_lifetime_seconds'] ?? 0)
        );
        $this->auth = new AuthService($database, $mailer, $config['security']);
        $this->work = new WorkService($database);
        $this->reports = new ReportService($database);
        $this->apiTokens = new ApiTokenService($database, $this->auth);
        $this->prefs = new PreferenceService($database);
        $this->visits = new VisitStatsService($database);
        $this->news = new NewsService($database);
        $this->blog = new BlogRepository($root . '/content/blog');
        $this->basePath = UrlPath::resolveBasePath($_SERVER, (string) ($config['app']['base_url'] ?? ''));
        $this->rememberCookieName = (string) ($config['session']['remember_cookie'] ?? 'hourflint_remember');
    }

    public function run(): void
    {
        $requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
        $requestPath = is_string($requestPath) ? $requestPath : '/';
        $path = UrlPath::stripBasePath($requestPath, $this->basePath);
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

        if ($path === '/api' || str_starts_with($path, '/api/')) {
            $this->serveApi($path, $method);
            return;
        }
        if ($path === '/mcp') {
            $this->serveMcp($method);
            return;
        }

        $this->session->start();
        $this->attemptRememberLogin();

        try {
            $this->route($path, $method);
            $this->countVisit($path, $method);
        } catch (\Throwable $e) {
            error_log(sprintf('Hourflint: unhandled %s on %s %s: %s in %s:%d', get_class($e), $method, $path, $e->getMessage(), $e->getFile(), $e->getLine()));
            http_response_code(500);
            $isDev = ($this->config['app']['env'] ?? 'production') === 'development';
            $this->render('error.php', [
                'message' => $isDev ? 'Unexpected error: ' . $e->getMessage() : 'Something went wrong. Please try again.',
            ]);
        }
    }

    /**
     * Adds a signed-out view of a public page to the daily totals. A visit is
     * the first such view of the day in a browser session; the marker lives in
     * the session the page has anyway, so this needs no extra cookie.
     */
    private function countVisit(string $path, string $method): void
    {
        if (!($this->config['stats']['visits'] ?? true) || $method !== 'GET' || http_response_code() !== 200
            || $this->currentUser() || str_contains((string) $this->requestHeader('Sec-Purpose'), 'prefetch')) {
            return;
        }
        if (!VisitStatsService::isCounted($path, $_SERVER)) {
            return;
        }
        $today = VisitStatsService::day(time());
        $newVisit = ($_SESSION['visit_day'] ?? null) !== $today;
        $_SESSION['visit_day'] = $today;

        // Counting must not hold up the visitor: let go of the session, finish
        // the response where the server allows it, and don't wait long for
        // another write. Missing a count is better than a slow page.
        session_write_close();
        foreach (['fastcgi_finish_request', 'litespeed_finish_request'] as $finish) {
            if (function_exists($finish)) {
                $finish();
                break;
            }
        }
        try {
            $this->database->pdo()->exec('PRAGMA busy_timeout = 250');
            $this->visits->record($path, $_SERVER, $newVisit);
        } catch (\Throwable $e) {
            error_log('Hourflint: could not count a visit: ' . $e->getMessage());
        }
    }

    /**
     * Signs out: replaces the session with an empty one under a new id. Today
     * stays marked as visited, so someone who has just signed out is not
     * counted as a new visitor on the page they land on.
     */
    private function endSession(): void
    {
        $this->csrf->clear();
        $_SESSION = ['visit_day' => VisitStatsService::day(time())];
        $this->session->regenerate();
    }

    /**
     * Wording for the news box, or null when news is turned off. Forms send
     * the id back, so we know which wording an answer was given to.
     *
     * @return array{label:string, hint:string, text:string, id:string}|null
     */
    private function newsOffer(): ?array
    {
        if (!($this->config['news']['enabled'] ?? false)) {
            return null;
        }
        $sender = trim((string) ($this->config['news']['sender'] ?? ''));
        $contact = trim((string) ($this->config['app']['contact_email'] ?? ''));
        $label = (string) $this->config['news']['label'];
        $hint = ($sender !== '' ? 'Sent by ' . $sender . '. ' : '') . 'Optional. You can unsubscribe at any time.'
            . ($contact !== '' ? ' Questions? ' . $contact : '');
        $text = $label . ' ' . $hint;
        return ['label' => $label, 'hint' => $hint, 'text' => $text, 'id' => hash('sha256', $text)];
    }

    /** The wording the submitted form showed; null if it showed none, or one that has changed since. */
    private function newsTextShown(): ?string
    {
        $offer = $this->newsOffer();
        return $offer !== null && ($_POST['news_offer'] ?? null) === $offer['id'] ? $offer['text'] : null;
    }

    private function isAdmin(?array $user): bool
    {
        return AdminStatsService::isAdmin($user, (array) ($this->config['admin']['emails'] ?? []));
    }

    private function route(string $path, string $method): void
    {
        if ($this->routeSite($path, $method)) {
            return;
        }

        if ($path === '/auth/register' && $method === 'GET') {
            $this->render('auth_request.php', ['purpose' => 'register', 'news_offer' => $this->newsOffer()]);
            return;
        }
        if ($path === '/auth/register' && $method === 'POST') {
            $this->requireCsrf();
            $email = (string) ($_POST['email'] ?? '');
            $name = trim((string) ($_POST['name'] ?? ''));
            $result = $this->auth->requestOtp('register', $email, $name, $this->ip(), (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
            // The latest answer counts, also when no new code is sent because
            // the last one for this address is too recent. The button for
            // another code has no news box, so it keeps the answer.
            $sameEmail = strtolower(trim($email)) === strtolower(trim((string) ($_SESSION['otp_register_email'] ?? '')));
            if (empty($_POST['resend']) && ($result['ok'] || $sameEmail)) {
                $shown = $this->newsTextShown();
                $_SESSION['otp_register_news'] = $shown === null ? null : ['text' => $shown, 'yes' => !empty($_POST['news'])];
            }
            if ($result['ok']) {
                $_SESSION['otp_register_name'] = $name;
                $_SESSION['otp_register_email'] = $email;
                $this->flash('success', 'Verification code sent.');
                $this->redirect('/auth/register/verify');
            }
            $this->flash('error', (string) $result['error']);
            $this->redirect(!empty($_POST['resend']) ? '/auth/register/verify' : '/auth/register');
        }
        if ($path === '/auth/register/verify' && $method === 'GET') {
            $this->render('auth_verify.php', [
                'purpose' => 'register',
                'email' => (string) ($_SESSION['otp_register_email'] ?? ''),
                'name' => (string) ($_SESSION['otp_register_name'] ?? ''),
                'resend_cooldown_seconds' => (int) ($this->config['security']['otp_resend_cooldown_seconds'] ?? 60),
                'resend_remaining_seconds' => $this->auth->resendCooldownSeconds('register', (string) ($_SESSION['otp_register_email'] ?? '')),
            ]);
            return;
        }
        if ($path === '/auth/register/verify' && $method === 'POST') {
            $this->requireCsrf();
            $email = (string) ($_SESSION['otp_register_email'] ?? ($_POST['email'] ?? ''));
            $name = (string) ($_SESSION['otp_register_name'] ?? '');
            $code = (string) ($_POST['code'] ?? '');
            $result = $this->auth->verifyOtp('register', $email, $code, $name);
            if ($result['ok']) {
                $userId = (int) $result['user_id'];
                $this->session->regenerate();
                $this->csrf->rotate();
                $_SESSION['user_id'] = $userId;
                $_SESSION['session_version'] = $this->auth->sessionVersion($userId);
                $newsAnswer = $_SESSION['otp_register_news'] ?? null;
                if (is_array($newsAnswer) && $this->newsOffer() !== null) {
                    // The form asked; leaving the box empty was a no.
                    if ($newsAnswer['yes']) {
                        $this->news->subscribe($userId, NewsService::SOURCE_SIGNUP, $newsAnswer['text']);
                    }
                    $this->news->markAnswered($userId);
                }
                unset($_SESSION['otp_register_name'], $_SESSION['otp_register_email'], $_SESSION['otp_register_news']);
                $this->flash('success', 'Welcome! Registration complete.');
                $this->redirect('/');
            }
            $this->flash('error', (string) $result['error']);
            $this->redirect('/auth/register/verify');
        }

        if ($path === '/auth/login' && $method === 'GET') {
            $this->render('auth_request.php', ['purpose' => 'login']);
            return;
        }
        if ($path === '/auth/login' && $method === 'POST') {
            $this->requireCsrf();
            $email = (string) ($_POST['email'] ?? '');
            $result = $this->auth->requestOtp('login', $email, null, $this->ip(), (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
            if ($result['ok']) {
                $_SESSION['otp_login_email'] = $email;
                $this->flash('success', 'Verification code sent.');
                $this->redirect('/auth/login/verify');
            }
            $this->flash('error', (string) $result['error']);
            $this->redirect(!empty($_POST['resend']) ? '/auth/login/verify' : '/auth/login');
        }
        if ($path === '/auth/login/verify' && $method === 'GET') {
            $this->render('auth_verify.php', [
                'purpose' => 'login',
                'email' => (string) ($_SESSION['otp_login_email'] ?? ''),
                'resend_cooldown_seconds' => (int) ($this->config['security']['otp_resend_cooldown_seconds'] ?? 60),
                'resend_remaining_seconds' => $this->auth->resendCooldownSeconds('login', (string) ($_SESSION['otp_login_email'] ?? '')),
            ]);
            return;
        }
        if ($path === '/auth/login/verify' && $method === 'POST') {
            $this->requireCsrf();
            $email = (string) ($_SESSION['otp_login_email'] ?? ($_POST['email'] ?? ''));
            $code = (string) ($_POST['code'] ?? '');
            $result = $this->auth->verifyOtp('login', $email, $code);
            if ($result['ok']) {
                $userId = (int) $result['user_id'];
                $rememberMe = !empty($_POST['remember_me']);
                $logoutOtherDevices = !empty($_POST['logout_other_devices']);
                $login = $this->auth->completeLogin($userId, $rememberMe, $logoutOtherDevices, $this->ip(), (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));

                $this->session->regenerate();
                $this->csrf->rotate();
                $_SESSION['user_id'] = $userId;
                $_SESSION['session_version'] = $login['session_version'];
                unset($_SESSION['otp_login_email']);

                if ($login['remember'] !== null) {
                    $this->setRememberCookie($login['remember']['selector'], $login['remember']['validator'], $login['remember']['expires_at']);
                }

                $this->flash('success', $logoutOtherDevices ? 'Logged in. Other devices have been signed out.' : 'Logged in.');
                $this->redirect('/');
            }
            $this->flash('error', (string) $result['error']);
            $this->redirect('/auth/login/verify');
        }

        // Public "how to delete your account" page. App stores ask for a URL
        // like this, so it is served even when the marketing site is off.
        if ($path === '/delete-account' && ($method === 'GET' || $method === 'HEAD')) {
            $this->renderSite('delete_account.php', [
                'page_title' => 'Delete your account | Hourflint',
                'meta_description' => 'How to permanently delete your Hourflint account and all of its data, from the website, the API, or if you can no longer sign in.',
                'canonical' => $this->absoluteUrl('/delete-account'),
                'contact_email' => trim((string) ($this->config['app']['contact_email'] ?? '')),
            ]);
            return;
        }

        // Link at the end of every news email. It needs no sign-in: the token
        // says whose it is. Opening it only asks, because mail scanners open
        // links too. The POST has no CSRF token, so that mail apps can use
        // the same URL for their own one-click button (RFC 8058).
        if ($path === '/unsubscribe' && in_array($method, ['GET', 'HEAD', 'POST'], true)) {
            $token = $_GET['t'] ?? null;
            $newsUserId = $this->news->userIdForToken($token);
            if ($newsUserId !== null && $method === 'POST') {
                $this->news->unsubscribe($newsUserId);
            }
            if ($newsUserId === null) {
                http_response_code(404);
            }
            $this->renderSite('unsubscribe.php', [
                'page_title' => 'Unsubscribe | Hourflint',
                'meta_description' => 'Stop news emails from Hourflint.',
                'canonical' => null,
                'noindex' => true,
                'news_enabled' => $this->newsOffer() !== null,
                'state' => $newsUserId === null ? 'unknown' : ($method === 'POST' || !$this->news->isSubscribed($newsUserId) ? 'done' : 'confirm'),
                'token' => is_string($token) ? $token : '',
                'contact_email' => trim((string) ($this->config['app']['contact_email'] ?? '')),
            ]);
            return;
        }

        if ($path === '/account/deleted' && $method === 'GET') {
            $this->renderSite('account_deleted.php', [
                'page_title' => 'Account deleted | Hourflint',
                'meta_description' => 'Your Hourflint account has been deleted.',
                'canonical' => null,
                'noindex' => true,
            ]);
            return;
        }

        if ($path === '/logout' && $method === 'POST') {
            $this->requireCsrf();
            $this->revokeRememberCookie();
            $this->endSession();
            $this->redirect('/auth/login');
        }

        $user = $this->requireUser();

        $autoStoppedMinutes = $this->work->applyAutoStop((int) $user['id']);
        if ($autoStoppedMinutes !== null) {
            $this->flash('error', 'Your timer was stopped automatically after ' . Util::formatHours($autoStoppedMinutes * 60)
                . '. If you stopped working earlier, open the entry in History and subtract the extra time.');
        }

        if ($path === '/' && $method === 'GET') {
            $this->renderDashboard($user);
            return;
        }

        $settingsActions = [
            '/categories/create' => fn() => $this->work->createCategory((int) $user['id'], (string) ($_POST['name'] ?? '')),
            '/categories/update' => fn() => $this->work->renameCategory((int) $user['id'], (int) ($_POST['category_id'] ?? 0), (string) ($_POST['name'] ?? '')),
            '/categories/delete' => fn() => $this->work->deleteCategory((int) $user['id'], (int) ($_POST['category_id'] ?? 0)),
            '/tasks/create' => fn() => $this->work->createTask((int) $user['id'], (int) ($_POST['category_id'] ?? 0), (string) ($_POST['name'] ?? '')),
            '/tasks/update' => fn() => $this->work->renameTask((int) $user['id'], (int) ($_POST['task_id'] ?? 0), (string) ($_POST['name'] ?? '')),
            '/tasks/delete' => fn() => $this->work->deleteTask((int) $user['id'], (int) ($_POST['task_id'] ?? 0)),
            '/settings/rows/update' => fn() => $this->work->updateCategoryAndTask(
                (int) $user['id'],
                (int) ($_POST['category_id'] ?? 0),
                (string) ($_POST['category_name'] ?? ''),
                isset($_POST['task_id']) && $_POST['task_id'] !== '' ? (int) $_POST['task_id'] : null,
                isset($_POST['task_name']) ? (string) $_POST['task_name'] : null
            ),
        ];
        if (isset($settingsActions[$path]) && $method === 'POST') {
            $this->requireCsrf();
            try {
                $settingsActions[$path]();
            } catch (\RuntimeException $e) {
                $this->flash('error', $e->getMessage());
            }
            $this->redirect(ViewState::settingsPath($_POST, 'grid_'));
        }

        if ($path === '/timer/start' && $method === 'POST') {
            $this->requireCsrf();
            try {
                $this->work->resolveOrCreateAndStartTimer(
                    (int) $user['id'],
                    (string) ($_POST['category_name'] ?? ''),
                    (string) ($_POST['task_name'] ?? ''),
                    isset($_POST['category_id']) && $_POST['category_id'] !== '' ? (int) $_POST['category_id'] : null,
                    isset($_POST['task_id']) && $_POST['task_id'] !== '' ? (int) $_POST['task_id'] : null
                );
            } catch (\RuntimeException $e) {
                $this->flash('error', $e->getMessage());
            }
            $this->redirect('/');
        }
        if ($path === '/timer/resume' && $method === 'POST') {
            $this->requireCsrf();
            try {
                $this->work->resumeTask((int) $user['id'], (int) ($_POST['task_id'] ?? 0));
            } catch (\RuntimeException $e) {
                $this->flash('error', $e->getMessage());
            }
            $this->redirect(ViewState::historyPath($_POST['range'] ?? null));
        }
        if ($path === '/timer/stop' && $method === 'POST') {
            $this->requireCsrf();
            $this->work->stopTimer((int) $user['id']);
            $this->redirect('/');
        }

        if ($path === '/entries/create' && $method === 'POST') {
            $this->requireCsrf();
            try {
                $this->work->createManualEntry((int) $user['id'], (int) ($_POST['task_id'] ?? 0), (string) ($_POST['started_at'] ?? ''), (string) ($_POST['ended_at'] ?? ''), (string) $user['timezone']);
            } catch (\RuntimeException $e) {
                $this->flash('error', $e->getMessage());
            }
            $this->redirect(ViewState::historyPath($_POST['range'] ?? null));
        }
        if ($path === '/entries/update' && $method === 'POST') {
            $this->requireCsrf();
            try {
                $this->work->updateEntry((int) $user['id'], (int) ($_POST['entry_id'] ?? 0), (string) ($_POST['started_at'] ?? ''), (string) ($_POST['ended_at'] ?? ''), (string) $user['timezone']);
            } catch (\RuntimeException $e) {
                $this->flash('error', $e->getMessage());
            }
            $this->redirect(ViewState::historyPath($_POST['range'] ?? null));
        }
        if ($path === '/entries/trim' && $method === 'POST') {
            $this->requireCsrf();
            $entryId = (int) ($_POST['entry_id'] ?? 0);
            try {
                $this->work->trimEntryEnd((int) $user['id'], $entryId, (int) ($_POST['minutes'] ?? 0) * 60);
            } catch (\RuntimeException $e) {
                $this->flash('error', $e->getMessage());
            }
            // Come back to the same entry, so its task stays open for another click.
            $this->redirect(ViewState::historyPath($_POST['range'] ?? null, 'entry-' . $entryId));
        }
        if ($path === '/entries/delete' && $method === 'POST') {
            $this->requireCsrf();
            $this->work->deleteEntry((int) $user['id'], (int) ($_POST['entry_id'] ?? 0));
            $this->redirect(ViewState::historyPath($_POST['range'] ?? null));
        }

        if ($path === '/reports' && $method === 'GET') {
            $options = $this->work->timerComposerOptions((int) $user['id']);
            $categoryId = (int) ($_GET['category_id'] ?? 0);
            $categoryId = in_array($categoryId, array_map('intval', array_column($options['categories'], 'id')), true) ? $categoryId : null;
            // A task from another category (the category was just changed) is dropped.
            $taskId = (int) ($_GET['task_id'] ?? 0);
            $taskCategory = array_column($options['tasks'], 'category_id', 'id')[$taskId] ?? null;
            if ($taskCategory === null || ($categoryId !== null && (int) $taskCategory !== $categoryId)) {
                $taskId = null;
            }
            $report = $this->reports->report(
                (int) $user['id'],
                (string) $user['timezone'],
                (string) ($_GET['range'] ?? '7d'),
                (string) ($_GET['aggregate'] ?? '24h'),
                (string) ($_GET['start'] ?? ''),
                $taskId,
                categoryId: $categoryId
            );
            $this->render('reports.php', [
                'report' => $report,
                'user' => $user,
                'category_options' => $options['categories'],
                'task_options' => $options['tasks'],
                'activity' => $this->reports->activity((int) $user['id'], (string) $user['timezone'], self::activityPeriod(), $categoryId, $taskId),
            ]);
            return;
        }

        // Anyone not listed in admin.emails gets the same 404 as any unknown page.
        if ($path === '/admin' && $method === 'GET' && $this->isAdmin($user)) {
            $this->render('admin.php', [
                'stats' => (new AdminStatsService($this->database, $this->visits))->overview(AdminStatsService::normalizeRange($_GET['days'] ?? null)),
                'visits_enabled' => (bool) ($this->config['stats']['visits'] ?? true),
            ]);
            return;
        }
        if ($path === '/admin/news.csv' && $method === 'GET' && $this->isAdmin($user)) {
            header('Content-Disposition: attachment; filename="news-subscribers-' . gmdate('Y-m-d') . '.csv"');
            $this->sendBody('text/csv; charset=UTF-8', $this->news->csv(fn(string $token): string => $this->absoluteUrl('/unsubscribe') . '?t=' . $token));
            return;
        }
        if ($path === '/admin/users' && $method === 'GET' && $this->isAdmin($user)) {
            $this->render('admin_users.php', [
                'user' => $user,
                'subscriber_count' => count($this->news->subscribers()),
                'news_enabled' => $this->newsOffer() !== null,
                'list' => (new AdminStatsService($this->database, $this->visits))->users(is_numeric($_GET['page'] ?? null) ? (int) $_GET['page'] : 1),
            ]);
            return;
        }

        if ($path === '/settings/api-tokens/create' && $method === 'POST') {
            $this->requireCsrf();
            $created = $this->apiTokens->create((int) $user['id'], (string) ($_POST['name'] ?? ''));
            // Shown once on the next settings page, then forgotten.
            $_SESSION['new_api_token'] = ['name' => $created['name'], 'token' => $created['token']];
            $this->redirect('/settings#api-tokens');
        }
        if ($path === '/settings/api-tokens/revoke' && $method === 'POST') {
            $this->requireCsrf();
            if ($this->apiTokens->revoke((int) $user['id'], (int) ($_POST['token_id'] ?? 0))) {
                $this->flash('success', 'Token revoked.');
            }
            $this->redirect('/settings#api-tokens');
        }

        if ($path === '/settings/news' && $method === 'POST') {
            $this->requireCsrf();
            $fromDashboard = ($_POST['from'] ?? '') === 'dashboard';
            if (!empty($_POST['news'])) {
                $shown = $this->newsTextShown();
                if ($shown !== null) {
                    $this->news->subscribe((int) $user['id'], $fromDashboard ? NewsService::SOURCE_DASHBOARD : NewsService::SOURCE_SETTINGS, $shown);
                } elseif (!$this->news->isSubscribed((int) $user['id'])) {
                    // A yes to wording that is no longer ours is not consent.
                    $this->flash('error', $this->newsOffer() === null ? 'News by email is no longer offered.' : 'This text has changed. Please read it and choose again.');
                    $this->redirect($fromDashboard ? '/' : '/settings#news');
                }
            } else {
                $this->news->unsubscribe((int) $user['id']);
            }
            $this->news->markAnswered((int) $user['id']);
            $this->flash('success', ($this->news->isSubscribed((int) $user['id']) ? 'You will get news by email.' : 'You will not get news by email.')
                . ($fromDashboard ? ' You can change this in Settings.' : ''));
            $this->redirect($fromDashboard ? '/' : '/settings#news');
        }

        if ($path === '/settings/account/delete' && $method === 'POST') {
            $this->requireCsrf();
            if (!self::isDeleteConfirmation($_POST['confirm'] ?? null)) {
                $this->flash('error', 'Type DELETE in the box to confirm deleting your account.');
                $this->redirect('/settings#delete-account');
            }
            $this->auth->deleteAccount((int) $user['id']);
            // The account's remember-me rows are gone with it; drop this
            // device's cookie and the session too.
            $this->clearRememberCookie();
            $this->endSession();
            $this->redirect('/account/deleted');
        }

        if ($path === '/settings' && $method === 'GET') {
            $grid = $this->work->settingsRows(
                (int) $user['id'],
                (string) ($_GET['sort'] ?? 'category'),
                (string) ($_GET['dir'] ?? 'asc'),
                (int) ($_GET['page'] ?? 1),
                (int) ($_GET['per'] ?? 10)
            );
            $newApiToken = $_SESSION['new_api_token'] ?? null;
            unset($_SESSION['new_api_token']);
            $this->render('settings.php', [
                'user' => $user,
                'categories' => $this->work->categoriesWithTasks((int) $user['id']),
                'grid' => $grid,
                'timezone_options' => Util::timezoneOptions(),
                'prefs' => $this->prefs->get((int) $user['id']),
                'api_tokens' => $this->apiTokens->listForUser((int) $user['id']),
                'new_api_token' => is_array($newApiToken) ? $newApiToken : null,
                'news_offer' => $this->newsOffer(),
                'news_subscribed' => $this->news->isSubscribed((int) $user['id']),
                'api_base_url' => $this->absoluteUrl('/api/v1'),
                'mcp_url' => $this->absoluteUrl('/mcp'),
            ]);
            return;
        }
        if ($path === '/settings' && $method === 'POST') {
            $this->requireCsrf();
            $theme = (string) ($_POST['theme'] ?? 'system');
            if (!in_array($theme, ['system', 'light', 'dark'], true)) {
                $theme = 'system';
            }
            $timezone = (string) ($_POST['timezone'] ?? 'UTC');
            if (!in_array($timezone, \DateTimeZone::listIdentifiers(), true)) {
                $timezone = 'UTC';
            }
            $stmt = $this->database->pdo()->prepare('UPDATE users SET theme = :theme, timezone = :timezone WHERE id = :id');
            $stmt->execute([':theme' => $theme, ':timezone' => $timezone, ':id' => $user['id']]);
            if (isset($_POST['auto_stop_hours'])) {
                $hours = is_numeric($_POST['auto_stop_hours']) ? (float) $_POST['auto_stop_hours'] : 0.0;
                $this->prefs->setAutoStopMinutes((int) $user['id'], (int) round($hours * 60));
            }
            $this->redirect('/settings');
        }

        http_response_code(404);
        $this->render('error.php', ['message' => 'Page not found.']);
    }

    // ---------------------------------------------------------------------
    // Public site: landing page, blog, feed, sitemap, robots.txt
    // ---------------------------------------------------------------------

    /** Serves public marketing pages. Returns false when the path is not one of them. */
    private function routeSite(string $path, string $method): bool
    {
        if ($method !== 'GET' && $method !== 'HEAD') {
            return false;
        }

        if (!($this->config['site']['enabled'] ?? true)) {
            if ($path === '/' && !$this->currentUser()) {
                $this->redirect('/auth/login');
            }
            return false;
        }

        if ($path === '/') {
            if ($this->currentUser()) {
                return false; // signed-in users get the dashboard
            }
            $this->renderSite('home.php', [
                'page_title' => 'Hourflint: free, open-source time tracker',
                'meta_description' => 'Hourflint is a free, open-source time tracker. Type a task, press start, and see where your hours go with clear daily, weekly and monthly reports. Use it online or host it yourself.',
                'canonical' => $this->absoluteUrl('/'),
                'posts' => array_slice($this->blog->all(), 0, 3),
                'faq' => SiteContent::faq(),
                'json_ld' => [
                    '@context' => 'https://schema.org',
                    '@graph' => [
                        $this->organizationJsonLd(),
                        [
                            '@type' => 'WebSite',
                            '@id' => $this->absoluteUrl('/') . '#website',
                            'name' => 'Hourflint',
                            'url' => $this->absoluteUrl('/'),
                            'inLanguage' => 'en',
                            'publisher' => ['@id' => $this->absoluteUrl('/') . '#organization'],
                        ],
                        [
                            '@type' => 'SoftwareApplication',
                            '@id' => $this->absoluteUrl('/') . '#software',
                            'name' => 'Hourflint',
                            'applicationCategory' => 'BusinessApplication',
                            'operatingSystem' => 'Web',
                            'url' => $this->absoluteUrl('/'),
                            'description' => 'Free, open-source time tracker with one-click start, stop and resume, clear reports, a JSON API and a built-in MCP server for AI assistants.',
                            'image' => $this->absoluteUrl('/assets/og-image.jpg'),
                            'license' => 'https://opensource.org/licenses/MIT',
                            'isAccessibleForFree' => true,
                            'sameAs' => [SiteContent::GITHUB_URL],
                            'publisher' => ['@id' => $this->absoluteUrl('/') . '#organization'],
                            'offers' => ['@type' => 'Offer', 'price' => '0', 'priceCurrency' => 'USD'],
                        ],
                        [
                            '@type' => 'FAQPage',
                            '@id' => $this->absoluteUrl('/') . '#faq',
                            'mainEntity' => array_map(static fn(array $item): array => [
                                '@type' => 'Question',
                                'name' => $item['q'],
                                'acceptedAnswer' => ['@type' => 'Answer', 'text' => $item['a']],
                            ], SiteContent::faq()),
                        ],
                    ],
                ],
            ]);
            return true;
        }

        if ($path === '/blog') {
            $this->renderSite('blog_index.php', [
                'page_title' => 'Blog | Hourflint',
                'meta_description' => 'Notes on time tracking, productivity and self-hosting from the Hourflint team.',
                'canonical' => $this->absoluteUrl('/blog'),
                'posts' => $this->blog->all(),
                'feed_url' => $this->absoluteUrl('/blog/feed.xml'),
            ]);
            return true;
        }

        if ($path === '/blog/feed.xml') {
            $this->sendBody('application/rss+xml; charset=UTF-8', $this->renderPartial('site/feed.php', [
                'posts' => array_slice($this->blog->all(), 0, 20),
                'site_url' => $this->absoluteUrl('/'),
                'feed_url' => $this->absoluteUrl('/blog/feed.xml'),
                'absolute_url' => fn(string $p): string => $this->absoluteUrl($p),
            ]));
            return true;
        }

        if (preg_match('#^/blog/([a-z0-9][a-z0-9-]*)$#', $path, $m)) {
            $post = $this->blog->find($m[1]);
            if ($post === null) {
                http_response_code(404);
                $this->renderSite('not_found.php', [
                    'page_title' => 'Post not found | Hourflint',
                    'meta_description' => 'This blog post does not exist.',
                    'canonical' => null,
                    'noindex' => true,
                ]);
                return true;
            }
            $postUrl = $this->absoluteUrl('/blog/' . $post['slug']);
            $this->renderSite('blog_post.php', [
                'page_title' => $post['title'] . ' | Hourflint',
                'meta_description' => $post['description'],
                'canonical' => $postUrl,
                'og_type' => 'article',
                'post' => $post,
                'more_posts' => array_slice(array_values(array_filter($this->blog->all(), static fn(array $p): bool => $p['slug'] !== $post['slug'])), 0, 2),
                'json_ld' => [
                    '@context' => 'https://schema.org',
                    '@type' => 'BlogPosting',
                    'headline' => $post['title'],
                    'description' => $post['description'],
                    'datePublished' => $post['date']->format('Y-m-d'),
                    'dateModified' => ($post['updated'] ?? $post['date'])->format('Y-m-d'),
                    'author' => ['@type' => 'Organization', 'name' => $post['author']],
                    'publisher' => $this->organizationJsonLd(),
                    'image' => $this->absoluteUrl('/assets/og-image.jpg'),
                    'inLanguage' => 'en',
                    'mainEntityOfPage' => $postUrl,
                    'url' => $postUrl,
                ] + ($post['tags'] !== [] ? ['keywords' => implode(', ', $post['tags'])] : []),
            ]);
            return true;
        }

        if ($path === '/sitemap.xml') {
            // The home page and blog index list the latest posts, so they
            // change when the newest post does.
            $postUrls = [];
            $latest = null;
            foreach ($this->blog->all() as $post) {
                $modified = ($post['updated'] ?? $post['date'])->format('Y-m-d');
                $latest = max($latest ?? $modified, $modified);
                $postUrls[] = ['loc' => $this->absoluteUrl('/blog/' . $post['slug']), 'lastmod' => $modified];
            }
            $urls = [
                ['loc' => $this->absoluteUrl('/'), 'lastmod' => $latest],
                ['loc' => $this->absoluteUrl('/blog'), 'lastmod' => $latest],
                ...$postUrls,
                ['loc' => $this->absoluteUrl('/delete-account'), 'lastmod' => null],
            ];
            $this->sendBody('application/xml; charset=UTF-8', $this->renderPartial('site/sitemap.php', ['urls' => $urls]));
            return true;
        }

        if ($path === '/llms.txt' || $path === '/llms-full.txt') {
            $llms = new LlmsText($this->blog->all(), fn(string $p): string => $this->absoluteUrl($p));
            $this->sendBody('text/markdown; charset=UTF-8', $path === '/llms.txt' ? $llms->index() : $llms->full());
            return true;
        }

        if ($path === '/robots.txt') {
            // AI crawlers are named explicitly to make allowing them a
            // deliberate choice. They share the rules of the "*" group:
            // a crawler that matches a named group ignores "*" entirely.
            $aiCrawlers = [
                'GPTBot', 'OAI-SearchBot', 'ChatGPT-User',
                'ClaudeBot', 'Claude-SearchBot', 'Claude-User',
                'PerplexityBot', 'Perplexity-User',
                'Google-Extended', 'Applebot-Extended', 'CCBot',
            ];
            $this->sendBody('text/plain; charset=UTF-8', implode("\n", [
                'User-agent: *',
                ...array_map(static fn(string $bot): string => 'User-agent: ' . $bot, $aiCrawlers),
                'Disallow: ' . UrlPath::appPath('/api/', $this->basePath),
                'Disallow: ' . UrlPath::appPath('/mcp', $this->basePath),
                'Disallow: ' . UrlPath::appPath('/auth/', $this->basePath),
                'Disallow: ' . UrlPath::appPath('/reports', $this->basePath),
                'Disallow: ' . UrlPath::appPath('/settings', $this->basePath),
                '',
                'Sitemap: ' . $this->absoluteUrl('/sitemap.xml'),
                '',
            ]));
            return true;
        }

        return false;
    }

    /** schema.org Organization for the site's JSON-LD (publisher of the app and blog). */
    private function organizationJsonLd(): array
    {
        return [
            '@type' => 'Organization',
            '@id' => $this->absoluteUrl('/') . '#organization',
            'name' => 'Hourflint',
            'url' => $this->absoluteUrl('/'),
            'logo' => ['@type' => 'ImageObject', 'url' => $this->absoluteUrl('/assets/icon-512.png'), 'width' => 512, 'height' => 512],
            'sameAs' => [SiteContent::GITHUB_URL],
        ];
    }

    private function renderSite(string $template, array $data): void
    {
        $data['template'] = $template;
        $data['current_user'] = $this->currentUser();
        $data['url'] = fn(string $path = '/'): string => UrlPath::appPath($path, $this->basePath);
        $data['absolute_url'] = fn(string $path = '/'): string => $this->absoluteUrl($path);
        $data['asset'] = fn(string $path): string => $this->assetUrl($path);

        extract($data, EXTR_SKIP);
        require $this->root . '/templates/site/layout.php';
    }

    /** Renders a template to a string (feeds, sitemaps). */
    private function renderPartial(string $template, array $data): string
    {
        $data['url'] = fn(string $path = '/'): string => UrlPath::appPath($path, $this->basePath);
        extract($data, EXTR_SKIP);
        ob_start();
        require $this->root . '/templates/' . $template;
        return (string) ob_get_clean();
    }

    private function sendBody(string $contentType, string $body): void
    {
        header('Content-Type: ' . $contentType);
        echo $body;
    }

    /**
     * Absolute URL for an app path, for canonical links, feeds and sitemaps.
     * Uses app.base_url when it is an absolute URL (recommended in
     * production), otherwise the request's scheme and host.
     */
    private function absoluteUrl(string $path): string
    {
        $base = trim((string) ($this->config['app']['base_url'] ?? ''));
        $parts = preg_match('#^https?://#i', $base) ? parse_url($base) : false;
        if (is_array($parts) && isset($parts['scheme'], $parts['host'])) {
            $origin = strtolower($parts['scheme']) . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        } else {
            $host = preg_replace('/[^A-Za-z0-9.:\-\[\]]/', '', (string) ($_SERVER['HTTP_HOST'] ?? 'localhost'));
            $origin = ($this->isHttps() ? 'https' : 'http') . '://' . ($host !== '' ? $host : 'localhost');
        }
        return $origin . UrlPath::appPath($path, $this->basePath);
    }

    // ---------------------------------------------------------------------
    // JSON API
    // ---------------------------------------------------------------------

    private function serveApi(string $path, string $method): void
    {
        // Some proxies and hosts reject PATCH/DELETE; let clients tunnel them through POST.
        $override = strtoupper((string) ($_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] ?? ''));
        if ($method === 'POST' && in_array($override, ['PATCH', 'DELETE'], true)) {
            $method = $override;
        }

        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');

        if ($method === 'OPTIONS') {
            header('Allow: GET, POST, PATCH, DELETE, OPTIONS');
            http_response_code(204);
            return;
        }

        try {
            $body = $this->apiRequestBody($method);
            $bearer = $this->bearerToken();
            $api = new ApiController($this->database, $this->auth, $this->work, $this->reports, $this->apiTokens, $this->prefs);
            [$status, $payload] = $api->handle(
                $method,
                $path,
                $_GET,
                $body,
                $bearer,
                $this->ip(),
                (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''),
                $bearer === null ? $this->apiSessionUserId($method) : null
            );
        } catch (Api\ApiException $e) {
            $status = $e->status;
            $payload = ['error' => ['code' => $e->errorCode, 'message' => $e->getMessage()]];
        } catch (\Throwable $e) {
            error_log(sprintf('Hourflint API: unhandled %s on %s %s: %s in %s:%d', get_class($e), $method, $path, $e->getMessage(), $e->getFile(), $e->getLine()));
            $status = 500;
            $payload = ['error' => ['code' => 'server_error', 'message' => 'Something went wrong. Please try again.']];
        }

        http_response_code($status);
        if ($payload !== null) {
            header('Content-Type: application/json; charset=UTF-8');
            echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        }
    }

    /** MCP (Model Context Protocol) endpoint for AI assistants; see App\Mcp\McpServer. */
    private function serveMcp(string $method): void
    {
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');

        try {
            $api = new ApiController($this->database, $this->auth, $this->work, $this->reports, $this->apiTokens, $this->prefs);
            [$status, $payload, $headers] = (new Mcp\McpServer($api))->handle(
                $method,
                $method === 'POST' ? (string) file_get_contents('php://input') : '',
                $this->bearerToken(),
                $this->ip(),
                (string) ($_SERVER['HTTP_USER_AGENT'] ?? '')
            );
        } catch (\Throwable $e) {
            error_log(sprintf('Hourflint MCP: unhandled %s: %s in %s:%d', get_class($e), $e->getMessage(), $e->getFile(), $e->getLine()));
            [$status, $payload, $headers] = [500, ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32603, 'message' => 'Internal error.']], []];
        }

        http_response_code($status);
        foreach ($headers as $name => $value) {
            header($name . ': ' . $value);
        }
        if ($payload !== null) {
            header('Content-Type: application/json; charset=UTF-8');
            echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        }
    }

    /** JSON object body (or form fields) for write requests. */
    private function apiRequestBody(string $method): array
    {
        if (!in_array($method, ['POST', 'PATCH', 'DELETE'], true)) {
            return [];
        }
        $contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
        if (str_contains($contentType, 'application/x-www-form-urlencoded') || str_contains($contentType, 'multipart/form-data')) {
            return $_POST;
        }

        $raw = (string) file_get_contents('php://input');
        if (trim($raw) === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || array_is_list($decoded) && $decoded !== []) {
            throw new Api\ApiException(400, 'bad_request', 'The request body must be a JSON object.');
        }
        return $decoded;
    }

    /**
     * Signed-in user of the browser session, for API calls made by the web
     * app's own pages (which have no bearer token). Writes must carry the
     * page's CSRF token in an X-CSRF-Token header; cross-site pages cannot
     * read it, and SameSite=Lax keeps the cookies off cross-site POSTs anyway.
     *
     * Returns null when there is no signed-in session, so the API answers 401.
     */
    private function apiSessionUserId(string $method): ?int
    {
        // Don't create session files for token clients that send no cookies.
        $sessionCookie = (string) ($this->config['session']['name'] ?? 'hourflint_session');
        if (!isset($_COOKIE[$sessionCookie]) && !isset($_COOKIE[$this->rememberCookieName])) {
            return null;
        }

        $this->session->start();
        try {
            // A page left open for hours may have lost its session; sign it
            // back in from the remember-me cookie like a page load would.
            $this->attemptRememberLogin();
            $user = $this->currentUser();
            if ($user === null) {
                return null;
            }
            if (!in_array($method, ['GET', 'HEAD'], true) && !$this->csrf->validate($this->requestHeader('X-CSRF-Token'))) {
                throw new Api\ApiException(403, 'csrf_failed', 'Missing or out-of-date X-CSRF-Token header. Reload the page and try again.');
            }
            return (int) $user['id'];
        } finally {
            // Release the session lock so a page's parallel API calls don't queue.
            session_write_close();
        }
    }

    private function requestHeader(string $name): ?string
    {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        return isset($_SERVER[$key]) ? (string) $_SERVER[$key] : null;
    }

    private function bearerToken(): ?string
    {
        // cPanel/FastCGI setups often hide Authorization; .htaccess copies it into the environment.
        $header = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
        if ($header === '' && function_exists('getallheaders')) {
            foreach (getallheaders() as $name => $value) {
                if (strcasecmp((string) $name, 'Authorization') === 0) {
                    $header = (string) $value;
                    break;
                }
            }
        }
        return preg_match('/^Bearer\s+(\S+)$/i', trim($header), $m) ? $m[1] : null;
    }

    private function renderDashboard(array $user): void
    {
        $categories = $this->work->categoriesWithTasks((int) $user['id'], true);
        $composer = $this->work->timerComposerOptions((int) $user['id']);
        $running = $this->work->runningEntry((int) $user['id']);
        $prefs = $this->prefs->get((int) $user['id']);
        // An explicit ?range= becomes the saved choice; the bare dashboard
        // (and every refresh of it) shows the saved range.
        $range = ReportService::normalizeRange($_GET['range'] ?? null, $prefs['history_range']);
        if ($range !== $prefs['history_range']) {
            $this->prefs->setHistoryRange((int) $user['id'], $range);
        }
        $history = $this->reports->history((int) $user['id'], $range);
        $this->render('dashboard.php', [
            'user' => $user,
            'categories' => $categories,
            'composer' => $composer,
            'running' => $running,
            'history' => $history,
            'activity' => $this->reports->activity((int) $user['id'], (string) $user['timezone'], self::activityPeriod()),
            'auto_stop_minutes' => $prefs['auto_stop_minutes'],
            'server_now_utc' => time(),
            // Asked once, for accounts that didn't see the question at sign-up.
            'news_offer' => $this->news->hasAnswered((int) $user['id']) ? null : $this->newsOffer(),
        ]);
    }

    /** ?activity= on the dashboard and reports; unknown values show the last 12 months. */
    private static function activityPeriod(): string
    {
        $period = $_GET['activity'] ?? null;
        return is_string($period) ? $period : ReportService::DEFAULT_ACTIVITY_PERIOD;
    }

    private function render(string $template, array $data = []): void
    {
        $data['template'] = $template;
        $data['csrf_token'] = $this->csrf->token();
        $data['flash'] = $_SESSION['flash'] ?? [];
        unset($_SESSION['flash']);
        $data['current_user'] = $this->currentUser();
        $data['is_admin'] = $this->isAdmin($data['current_user']);
        $data['base_path'] = $this->basePath;
        $data['url'] = fn(string $path = '/'): string => UrlPath::appPath($path, $this->basePath);
        $data['asset'] = fn(string $path): string => $this->assetUrl($path);

        extract($data, EXTR_SKIP);
        require $this->root . '/templates/layout.php';
    }

    /**
     * URL for a file under public/, stamped with its modification time so a
     * deploy changes the URL and CDN or browser caches fetch the new copy.
     */
    private function assetUrl(string $path): string
    {
        $url = UrlPath::appPath($path, $this->basePath);
        $publicDirs = [];
        if (!empty($_SERVER['SCRIPT_FILENAME'])) {
            $publicDirs[] = dirname((string) $_SERVER['SCRIPT_FILENAME']);
        }
        $publicDirs[] = $this->root . '/public';
        foreach ($publicDirs as $dir) {
            $mtime = @filemtime($dir . '/' . ltrim($path, '/'));
            if ($mtime !== false) {
                return $url . '?v=' . $mtime;
            }
        }
        return $url;
    }

    private function requireUser(): array
    {
        $user = $this->currentUser();
        if (!$user) {
            $this->redirect('/auth/login');
        }
        return $user;
    }

    private function currentUser(): ?array
    {
        if ($this->currentUserResolved) {
            return $this->currentUserCache;
        }
        $this->currentUserResolved = true;

        $id = (int) ($_SESSION['user_id'] ?? 0);
        if ($id <= 0) {
            return $this->currentUserCache = null;
        }

        $user = $this->auth->findUserById($id);
        if (!$user) {
            unset($_SESSION['user_id'], $_SESSION['session_version']);
            return $this->currentUserCache = null;
        }

        if ((int) ($_SESSION['session_version'] ?? -1) !== $this->auth->sessionVersion($id)) {
            // Session was invalidated elsewhere (e.g. "log out of other devices").
            unset($_SESSION['user_id'], $_SESSION['session_version']);
            $this->revokeRememberCookie();
            return $this->currentUserCache = null;
        }

        return $this->currentUserCache = $user;
    }

    /**
     * If there is no active session but a valid "remember me" cookie is
     * present, transparently re-establishes the session without requiring
     * another OTP.
     */
    private function attemptRememberLogin(): void
    {
        if (!empty($_SESSION['user_id'])) {
            return;
        }

        $cookie = $_COOKIE[$this->rememberCookieName] ?? null;
        if (!is_string($cookie) || $cookie === '') {
            return;
        }

        $result = $this->auth->loginFromRememberToken($cookie);
        if ($result === null) {
            $this->clearRememberCookie();
            return;
        }

        $this->session->regenerate();
        $_SESSION['user_id'] = $result['user_id'];
        $_SESSION['session_version'] = $result['session_version'];
        $this->setRememberCookie($result['selector'], $result['validator'], $result['expires_at']);
    }

    private function setRememberCookie(string $selector, string $validator, int $expiresAt): void
    {
        setcookie($this->rememberCookieName, $selector . ':' . $validator, [
            'expires' => $expiresAt,
            'path' => '/',
            'domain' => '',
            'secure' => $this->isHttps(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        $_COOKIE[$this->rememberCookieName] = $selector . ':' . $validator;
    }

    private function clearRememberCookie(): void
    {
        setcookie($this->rememberCookieName, '', [
            'expires' => time() - 3600,
            'path' => '/',
            'domain' => '',
            'secure' => $this->isHttps(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        unset($_COOKIE[$this->rememberCookieName]);
    }

    /**
     * Revokes the current device's remember-me token (DB row + cookie).
     * Used on explicit logout so a stolen/cached cookie cannot resurrect
     * the session after the user signs out.
     */
    private function revokeRememberCookie(): void
    {
        $cookie = $_COOKIE[$this->rememberCookieName] ?? null;
        if (is_string($cookie) && str_contains($cookie, ':')) {
            [$selector] = explode(':', $cookie, 2);
            if ($selector !== '') {
                $this->auth->revokeRememberTokenBySelector($selector);
            }
        }
        $this->clearRememberCookie();
    }

    private function isHttps(): bool
    {
        return Util::isHttps($_SERVER);
    }

    private function requireCsrf(): void
    {
        if ($this->csrf->validate($_POST['_csrf'] ?? null)) {
            return;
        }

        // Don't dead-end the user on a 500 page: send them back to where they
        // were with a fresh token so they can simply retry the action.
        $this->flash('error', 'Your session expired or the form was out of date. Please try again.');
        $this->redirect($this->refererAppPath() ?? '/');
    }

    /** Same-origin Referer converted to an app-relative path, or null. */
    private function refererAppPath(): ?string
    {
        $referer = (string) ($_SERVER['HTTP_REFERER'] ?? '');
        if ($referer === '') {
            return null;
        }
        $parts = parse_url($referer);
        if (!is_array($parts) || !isset($parts['host'], $parts['path'])) {
            return null;
        }
        $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
        $refHost = strtolower($parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : ''));
        if ($host === '' || $refHost !== $host) {
            return null;
        }
        if (!UrlPath::isUnderBasePath($parts['path'], $this->basePath)) {
            return null;
        }
        $path = UrlPath::stripBasePath($parts['path'], $this->basePath);
        if (!str_starts_with($path, '/') || str_starts_with($path, '//')) {
            return null;
        }
        return $path . (isset($parts['query']) ? '?' . $parts['query'] : '');
    }

    /** The Settings "Delete account" form must have DELETE typed in its confirm box. */
    public static function isDeleteConfirmation(mixed $value): bool
    {
        return is_string($value) && trim($value) === 'DELETE';
    }

    private function flash(string $type, string $message): void
    {
        $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
    }

    private function redirect(string $path): void
    {
        header('Location: ' . UrlPath::appPath($path, $this->basePath));
        exit;
    }

    private function ip(): string
    {
        return substr((string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown'), 0, 45);
    }
}
