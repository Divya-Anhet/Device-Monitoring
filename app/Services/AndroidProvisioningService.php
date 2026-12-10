<?php

namespace App\Services;

/** Builds the Android Enterprise QR payload. Call right after device creation, while the plaintext ENROLL token is still available. */
class AndroidProvisioningService
{
    public function payload(string $plainEnrollToken): array
    {
        $pkg = config('monitoring.android.package', 'com.company.deviceagent');

        return [
            'android.app.extra.PROVISIONING_DEVICE_ADMIN_COMPONENT_NAME' => "$pkg/.AdminReceiver",
            'android.app.extra.PROVISIONING_DEVICE_ADMIN_PACKAGE_DOWNLOAD_LOCATION' => config('monitoring.android.apk_url'),
            'android.app.extra.PROVISIONING_DEVICE_ADMIN_SIGNATURE_CHECKSUM' => config('monitoring.android.signature_checksum'),
            'android.app.extra.PROVISIONING_LEAVE_ALL_SYSTEM_APPS_ENABLED' => true,
            'android.app.extra.PROVISIONING_ADMIN_EXTRAS_BUNDLE' => [
                'server_url' => rtrim(config('app.url'), '/'),
                'enrollment_token' => $plainEnrollToken,
            ],
        ];
    }

    public function json(string $plainEnrollToken): string
    {
        return json_encode($this->payload($plainEnrollToken), JSON_UNESCAPED_SLASHES);
    }
}
