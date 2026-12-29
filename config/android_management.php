<?php

return [
    'enabled' => (bool) env('ANDROID_MANAGEMENT_ENABLED', false),
    'policies_enabled' => (bool) env('ANDROID_POLICY_MANAGEMENT_ENABLED', false),
    'experience_enabled' => (bool) env('ANDROID_EXPERIENCE_ENABLED', false),
    'enterprise_apps_enabled' => (bool) env('ANDROID_ENTERPRISE_APPS_ENABLED', false),
    'trusted_signers' => json_decode((string) env('ANDROID_APK_SIGNERS_JSON', '{}'), true) ?: [],
    'apksigner' => env('ANDROID_APKSIGNER', 'apksigner'),
    'apksigner_java' => env('ANDROID_APKSIGNER_JAVA', 'java'),
    'kiosk_offline_seconds' => json_decode((string) env('ANDROID_KIOSK_OFFLINE_SECONDS_BY_ORG', '{}'), true) ?: [],
    'aapt' => env('ANDROID_AAPT', 'aapt'),
];
