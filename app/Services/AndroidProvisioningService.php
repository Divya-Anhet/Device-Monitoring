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

    public function canIssueManagedQr(): bool
    {
        foreach ([config('app.url'), config('monitoring.android.apk_url')] as $url) {
            $parts = is_string($url) ? parse_url($url) : false;
            if (! $parts || ! filter_var($url, FILTER_VALIDATE_URL)
                || ($parts['scheme'] ?? null) !== 'https' || empty($parts['host'])
                || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
                return false;
            }
        }

        return parse_url(config('app.url'), PHP_URL_QUERY) === null
            && config('monitoring.android.package', 'com.company.deviceagent') === 'com.company.deviceagent'
            && preg_match('/^[A-Za-z0-9_-]{43}$/D', (string) config('monitoring.android.signature_checksum')) === 1;
    }

    public function managedJson(string $token): string
    {
        if (! $this->canIssueManagedQr()) {
            throw new \LogicException('Managed provisioning requires HTTPS and a signing certificate checksum.');
        }

        return json_encode($this->payload($token), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    public function json(string $plainEnrollToken): string
    {
        return json_encode($this->payload($plainEnrollToken), JSON_UNESCAPED_SLASHES);
    }
}
