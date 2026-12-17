<?php
// Copy to config.php (never commit config.php) and fill in.
return [
    'env' => 'production',            // 'dev' enables the local dev login and error details
    'dev_login' => false,             // only honoured when env = dev
    'app_url' => 'https://www.cass.se/bookkeeping', // full public URL, no trailing slash
    'base_path' => '/bookkeeping',    // URL path the app is served under
    'timezone' => 'Europe/Stockholm',
    'default_locale' => 'sv',

    'db' => [
        'host' => 'localhost',
        'port' => 3306,
        'name' => '',
        'user' => '',
        'pass' => '',
    ],

    // Auth0 "Regular Web Application". Allowed Callback URL: {app_url}/callback,
    // Allowed Logout URL: {app_url}/
    'auth0' => [
        'domain' => '',               // e.g. cass.eu.auth0.com
        'client_id' => '',
        'client_secret' => '',
        'cookie_secret' => '',        // long random string: php -r "echo bin2hex(random_bytes(32));"
    ],

    // One-time setup: open {app_url}/install?key=<setup_key> to create the tables. Remove afterwards.
    'setup_key' => '',

    // These e-mails become super admins on login. The very first user is always super admin.
    // AI receipt reading (Claude). Leave the key empty to turn the feature off.
    'anthropic_api_key' => '',
    'ai_model' => 'claude-opus-5-5',
    // Monthly AI budget (USD) per client, shared by all its companies. 0 = no limit.
    'ai_monthly_limit_usd' => 25,
    // Let anyone who signs in create their own client + companies (false: only clients you create in /admin)
    'allow_self_signup' => false,
    'super_admin_emails' => [],

    // Outgoing e-mail for invoices. one.com: create a mailbox (e.g. faktura@yourdomain.se), then
    // host send.one.com, port 465 + 'ssl' (or 587 + 'tls'), user/from = that address, pass = its password.
    // transport: 'smtp' | 'mail' (PHP mail()) | 'log' (writes .eml files to storage/logs/mail, for testing)
    'mail' => [
        'transport' => 'smtp',
        'host' => '',
        'port' => 465,
        'secure' => 'ssl',
        'user' => '',
        'pass' => '',
        'from_email' => '',
        'from_name' => 'Cass Bookkeeping',
    ],

    // Daily reminders (deadlines to the company, payment reminders to customers). Let an external cron
    // service (e.g. cron-job.org) open {app_url}/cron/reminders?key=<cron_key> once a day, around 07:00.
    // Empty = the URL answers 404 and nothing is sent automatically. php -r "echo bin2hex(random_bytes(24));"
    'cron_key' => '',

    // SMS through Cellsynt, for reminders. Empty username = SMS off. originator: sender name, max 11 characters.
    // transport 'log' writes to storage/logs/sms.log instead of sending (testing).
    'sms' => [
        'transport' => 'cellsynt',
        'username' => '',
        'password' => '',
        'originator' => 'Cass',
    ],

    // Where attachments are stored. Keep it outside the web root if the host allows.
    'storage_path' => __DIR__ . '/storage',
];
