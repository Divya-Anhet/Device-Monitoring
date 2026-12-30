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
    'apk_max_upload_mib' => (int) env('ANDROID_APK_MAX_UPLOAD_MIB', 200),
    'apk_proxy_body_max_mib' => (int) env('ANDROID_APK_PROXY_BODY_MAX_MIB', 0),
    'apk_storage_reserve_mib' => (int) env('ANDROID_APK_STORAGE_RESERVE_MIB', 512),
];
