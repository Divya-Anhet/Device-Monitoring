<?php

return [
    'heartbeat_interval' => env('MONITORING_HEARTBEAT_INTERVAL', 10),
    'offline_after_seconds' => env('MONITORING_OFFLINE_AFTER_SECONDS', 60),
    'command_timeout_seconds' => env('MONITORING_COMMAND_TIMEOUT_SECONDS', 120),
    'allowed_command_types' => [
        'lock',
        'unlock',
        'restart',
    ],
    'ignored_system_processes' => [
        'LockApp.exe',
        'LogonUI.exe',
        'SearchHost.exe',
        'ShellExperienceHost.exe',
        'StartMenuExperienceHost.exe',
        'TextInputHost.exe',
    ],
];
