<?php

return [
    'app' => [
        'env' => getenv('APP_ENV') ?: 'production',
        'base_url' => getenv('APP_BASE_URL') ?: '',
        'timezone' => getenv('APP_TIMEZONE') ?: 'UTC',
        // Shown on the public /delete-account page for people who can't sign
        // in. Leave empty to point them at the site administrator instead.
        'contact_email' => getenv('APP_CONTACT_EMAIL') ?: '',
    ],
    'site' => [
        // Public landing page and blog at / and /blog. Set to false on a
        // private instance to send visitors straight to the sign-in page.
        'enabled' => true,
    ],
    'admin' => [
        // Accounts that can open /admin (usage totals). Empty means nobody.
        // ADMIN_EMAILS is a comma-separated list.
        'emails' => array_values(array_filter(array_map('trim', explode(',', getenv('ADMIN_EMAILS') ?: '')))),
    ],
    'news' => [
        // Offer an optional "email me news" box at sign-up and in Settings.
        // Admins can export the people who ticked it from /admin.
        'enabled' => false,
        // The wording next to the box.
        'label' => 'Email me about new apps and features.',
        // Who the news comes from, e.g. your name or company.
        'sender' => '',
    ],
    'stats' => [
        // Count visits to the public pages as anonymous daily totals.
        'visits' => true,
    ],
    'db' => [
        'path' => __DIR__ . '/../var/data/app.sqlite',
    ],
    'security' => [
        'csrf_key' => '_csrf_token',
        'otp_ttl_seconds' => 600,
        'otp_max_attempts' => 5,
        'otp_resend_cooldown_seconds' => 60,
        'otp_email_window_seconds' => 3600,
        'otp_email_max_requests' => 5,
        'otp_ip_window_seconds' => 3600,
        'otp_ip_max_requests' => 20,
        'remember_me_ttl_seconds' => 30 * 24 * 3600,
        // One existing account that signs in with a fixed 6-digit code
        // instead of an emailed one, for demos and app store reviews. No
        // email is sent for it. Anyone who knows the code can sign in, so use
        // an account with sample data only. An empty email turns it off.
        // After max_failures_per_day wrong codes in 24 hours it pauses, and
        // the account gets ordinary emailed codes until the count drops.
        'demo_login' => [
            'email' => '',
            'code' => '',
            'max_failures_per_day' => 20,
        ],
    ],
    'mail' => [
        'transport' => (getenv('APP_ENV') ?: 'production') === 'development' ? 'log' : 'mail',
        'from_address' => getenv('MAIL_FROM_ADDRESS') ?: 'no-reply@example.com',
        'from_name' => getenv('MAIL_FROM_NAME') ?: 'Hourflint',
        'log_path' => __DIR__ . '/../var/log/mail.log',
        // Production send attempts (metadata only, no OTP codes).
        'send_log_path' => __DIR__ . '/../var/log/mail-send.log',
    ],
    'session' => [
        'name' => 'hourflint_session',
        'remember_cookie' => 'hourflint_remember',
        'csrf_cookie' => 'hourflint_csrf',
        'save_path' => __DIR__ . '/../var/sessions',
        'idle_lifetime_seconds' => 7 * 24 * 3600,
    ],
];
