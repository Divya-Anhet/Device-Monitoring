<?php

return [
    'enabled' => (bool) env('EMM_ENABLED', false),
    'wipe_enabled' => (bool) env('EMM_WIPE_ENABLED', false),
    'provider' => env('EMM_PROVIDER', 'manageengine'),

    'manageengine' => [
        'base_url' => rtrim((string) env('EMM_BASE_URL', ''), '/'),
        'accounts_url' => rtrim((string) env('EMM_ZOHO_ACCOUNTS_URL', 'https://accounts.zoho.com'), '/'),
        'client_id' => env('EMM_ZOHO_CLIENT_ID'),
        'client_secret' => env('EMM_ZOHO_CLIENT_SECRET'),
        'refresh_token' => env('EMM_ZOHO_REFRESH_TOKEN'),
        'timeout_seconds' => (int) env('EMM_HTTP_TIMEOUT', 15),
        'retry_times' => (int) env('EMM_SAFE_RETRY_TIMES', 2),
        'wipe_action' => env('EMM_MANAGEENGINE_WIPE_ACTION', 'complete_wipe'),
    ],
];
