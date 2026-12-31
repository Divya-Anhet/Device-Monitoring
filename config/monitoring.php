<?php

return [
    'heartbeat_interval' => env('MONITORING_HEARTBEAT_INTERVAL', 5),
    'consent_version' => (int) env('MONITORING_CONSENT_VERSION', 1),
    'offline_after_seconds' => env('MONITORING_OFFLINE_AFTER_SECONDS', 60),
    'offline_grace_lock_enabled' => (bool) env('MONITORING_OFFLINE_GRACE_LOCK_ENABLED', false),
    'long_offline_hours' => (int) env('MONITORING_LONG_OFFLINE_HOURS', 24),
    'command_timeout_seconds' => env('MONITORING_COMMAND_TIMEOUT_SECONDS', 120),
    'allowed_command_types' => [
        'lock',
        'unlock',
        'restart',
        'update_server_url',
        'wipe',
        'install_app',
        'uninstall_app',
    ],
    'wipe' => [
        'enabled' => (bool) env('WIPE_DEVICE_ENABLED', false),
        'ttl_seconds' => (int) env('WIPE_COMMAND_TTL_SECONDS', 3600),
        'allow_windows' => (bool) env('ALLOW_WINDOWS_WIPE', false),
    ],
    'location' => [
        'retention_days' => (int) env('LOCATION_RETENTION_DAYS', 30),
        'default_interval_seconds' => (int) env('ANDROID_LOCATION_INTERVAL_SECONDS', 300),
    ],
    'allowed_server_domains' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('ALLOWED_SERVER_DOMAINS', 'monitor.araza.co.in,deicemonitoring.duckdns.org'))
    ))),
    'ignored_system_processes' => [
        'LockApp.exe',
        'LogonUI.exe',
        'SearchHost.exe',
        'ShellExperienceHost.exe',
        'StartMenuExperienceHost.exe',
        'TextInputHost.exe',
    ],
    'screen_view' => [
        'heartbeat_interval' => 3,
        'consent_timeout' => (int) env('SCREEN_VIEW_CONSENT_TIMEOUT', 30),
        'android_frame_interval_ms' => (int) env('ANDROID_SCREEN_FRAME_INTERVAL_MS', 750),
        'frame_interval' => (int) env('SCREEN_VIEW_FRAME_INTERVAL', 2),
        'max_duration' => (int) env('SCREEN_VIEW_MAX_DURATION', 900),
        'frame_max_bytes' => (int) env('SCREEN_VIEW_FRAME_MAX_BYTES', 1500000),
        'frame_stale_seconds' => (int) env('SCREEN_VIEW_FRAME_STALE_SECONDS', 15),
    ],
    'remote_support' => [
        'enabled' => (bool) env('RUSTDESK_SUPPORT_ENABLED', false),
        'audit_url' => env('RUSTDESK_AUDIT_URL'),
        'audit_token' => env('RUSTDESK_AUDIT_TOKEN'),
    ],
    'android' => [
        'package' => env('ANDROID_AGENT_PACKAGE', 'com.company.deviceagent'),
        'apk_url' => env('ANDROID_AGENT_APK_URL'),
        'signature_checksum' => env('ANDROID_AGENT_SIGNATURE_CHECKSUM'),
        'show_provisioning_qr' => (bool) env('ANDROID_SHOW_PROVISIONING_QR', false),
    ],
    'remote_control' => [
        'approval_timeout' => (int) env('REMOTE_CONTROL_APPROVAL_TIMEOUT', 120),
        'rustdesk_server_host' => env('RUSTDESK_SERVER_HOST', 'monitor.araza.co.in'),
        'rustdesk_apk_url' => env('RUSTDESK_ANDROID_APK_URL', 'https://github.com/rustdesk/rustdesk/releases/latest'),
    ],
    'platform' => [
        'windows' => [
            'heartbeat_interval' => (int) env('MONITORING_HEARTBEAT_INTERVAL', 5),
            'offline_after_seconds' => (int) env('MONITORING_OFFLINE_AFTER_SECONDS', 60),
            'command_timeout_seconds' => (int) env('MONITORING_COMMAND_TIMEOUT_SECONDS', 120),
        ],
        'android' => [
            'heartbeat_interval' => (int) env('MONITORING_ANDROID_HEARTBEAT_INTERVAL', 30),
            'offline_after_seconds' => (int) env('MONITORING_ANDROID_OFFLINE_AFTER_SECONDS', 120),
            'command_timeout_seconds' => (int) env('MONITORING_ANDROID_COMMAND_TIMEOUT_SECONDS', 300),
        ],
    ],
];
