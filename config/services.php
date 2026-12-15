<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'teams' => [
        // Power Automate "When an HTTP request is received" endpoint that posts
        // to a Teams channel. Carries a signature token — keep it in .env only.
        'flow_url' => env('TEAMS_FLOW_URL'),
        // Separate Power Automate endpoint triggered each morning when someone
        // has a birthday or work anniversary today. Also signature-bearing —
        // keep it in .env only.
        'celebrations_flow_url' => env('TEAMS_CELEBRATIONS_FLOW_URL'),
        // Who to @mention for approval when the employee's department has no
        // team leader set.
        'default_approver' => env('TEAMS_DEFAULT_APPROVER', 'gee@digitalfeet.com'),

        // Identifier for the Teams *app package* (the tab employees install),
        // which is distinct from the Entra application ID used to sign them in.
        // A GUID, fixed for the life of the app: changing it makes Teams treat
        // an upload as a brand new app instead of an update. Only read when
        // building the package with `php artisan teams:package`.
        'app_id' => env('TEAMS_APP_ID'),
    ],

    'biometric_webhook' => [
        // Shared secret the biometric/SharePoint Power Automate flow must send
        // in the X-Webhook-Secret header. Keep it in .env only.
        'secret' => env('BIOMETRIC_WEBHOOK_SECRET'),
    ],

    'portal' => [
        // Shared token the DF Portal sends in the X-Portal-Token header to read
        // leaves and holidays (/api/portal/*). The portal keeps the same value
        // as HRAPP_TOKEN. Keep it in .env only.
        'token' => env('PORTAL_API_TOKEN'),
    ],

    'payroll' => [
        // Shared token the payroll app sends in the X-Payroll-Token header to
        // read employees, holidays, requests and punches (/api/payroll/*). The
        // payroll app keeps the same value as HR_APP_TOKEN. Keep it in .env only.
        'token' => env('PAYROLL_API_TOKEN'),
    ],

    'microsoft' => [
        'client_id' => env('MICROSOFT_CLIENT_ID'),
        'client_secret' => env('MICROSOFT_CLIENT_SECRET'),
        'redirect' => env('MICROSOFT_REDIRECT_URI', '/admin/auth/microsoft/callback'),
        // Use a specific Entra tenant ID, or "common" to allow any org account.
        'tenant' => env('MICROSOFT_TENANT_ID', 'common'),
    ],

    'sharepoint' => [
        // Mirror biometric punches into the SharePoint "Timekeeping" list via
        // Microsoft Graph (app-only). Off unless explicitly enabled, so the
        // scanner works with the local attendance_logs table alone by default.
        'timekeeping_enabled' => env('SHAREPOINT_TIMEKEEPING_ENABLED', false),

        // App-only (client credentials) registration. These can be the same
        // credentials the DF Portal uses — the granted Graph application
        // permissions belong to the registration, not to a single app.
        'client_id' => env('SHAREPOINT_CLIENT_ID'),
        'client_secret' => env('SHAREPOINT_CLIENT_SECRET'),
        'tenant_id' => env('SHAREPOINT_TENANT_ID'),
        'site_id' => env('SHAREPOINT_SITE_ID'),

        // Display name of the target list and the internal name of its email
        // column (DF Portal's "Email" column is internally named "Class").
        'list_name' => env('SHAREPOINT_TIMEKEEPING_LIST', 'Timekeeping'),
        'email_field' => env('SHAREPOINT_TIMEKEEPING_EMAIL_FIELD', 'Class'),

        // The "Active Employees" workbook is the authority for which biometric
        // ids may be mirrored to Timekeeping and which email to use. Search term
        // locates the file in the site drive; the map is cached for this many
        // hours (refreshed daily by zkteco:refresh-employees).
        'employees_search' => env('SHAREPOINT_EMPLOYEES_SEARCH', 'Active Employees'),
        'employees_cache_hours' => (int) env('SHAREPOINT_EMPLOYEES_CACHE_HOURS', 24),
    ],

    'gif' => [
        // Which GIF search provider to use: "giphy" or "tenor".
        'provider' => env('GIF_PROVIDER', 'giphy'),
        'giphy_key' => env('GIPHY_API_KEY'),
        'tenor_key' => env('TENOR_API_KEY'),
        'rating' => env('GIF_RATING', 'pg'),
    ],

    'chrome' => [
        // Absolute path to a Chrome/Chromium binary for Browsershot (PDF
        // rendering). Leave null to let Browsershot auto-detect. Set this when
        // Puppeteer-managed Chrome isn't auto-resolved, e.g. on Windows/Herd.
        'path' => env('BROWSERSHOT_CHROME_PATH'),
        'node_binary' => env('BROWSERSHOT_NODE_BINARY'),
        'npm_binary' => env('BROWSERSHOT_NPM_BINARY'),
    ],

];
