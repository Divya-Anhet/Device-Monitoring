<?php

namespace App\Services;

/** Builds Android Enterprise provisioning QR payloads. */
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
        return $this->readinessIssues() === [];
    }

    public function readinessIssues(bool $secureRequest = true): array
    {
        $issues = [];
        $appUrl = config('app.url');
        $apkUrl = config('monitoring.android.apk_url');
        $checksum = config('monitoring.android.signature_checksum');

        if (! $secureRequest) {
            $issues[] = 'Open this dashboard over HTTPS. If you already did, ask IT to verify the trusted reverse proxy settings.';
        }
        if (! $this->validHttpsUrl($appUrl) || parse_url($appUrl, PHP_URL_QUERY) !== null) {
            $issues[] = 'Set APP_URL to the public HTTPS server base URL without a query string.';
        }
        if (blank($apkUrl)) {
            $issues[] = 'Set ANDROID_AGENT_APK_URL to the HTTPS download URL of the signed Device Agent APK.';
        } elseif (! $this->validHttpsUrl($apkUrl)) {
            $issues[] = 'ANDROID_AGENT_APK_URL must be a valid HTTPS URL without embedded credentials or a fragment.';
        }
        if (blank($checksum)) {
            $issues[] = 'Set ANDROID_AGENT_SIGNATURE_CHECKSUM to the signed APK certificate checksum.';
        } elseif (! is_string($checksum) || preg_match('/^[A-Za-z0-9_-]{43}$/D', $checksum) !== 1) {
            $issues[] = 'ANDROID_AGENT_SIGNATURE_CHECKSUM must be an unpadded Base64URL SHA-256 certificate checksum.';
        }
        $package = (string) config('monitoring.android.package', 'com.company.deviceagent');
        if ($package === '' || strlen($package) > 191 || preg_match('/^[A-Za-z][A-Za-z0-9_]*(\.[A-Za-z][A-Za-z0-9_]*)+$/D', $package) !== 1) {
            $issues[] = 'Set ANDROID_AGENT_PACKAGE to a valid reverse-DNS Android Custom DPC package name.';
        }

        return $issues;
    }

    private function validHttpsUrl(mixed $url): bool
    {
        $parts = is_string($url) ? parse_url($url) : false;

        return $parts && filter_var($url, FILTER_VALIDATE_URL)
            && ($parts['scheme'] ?? null) === 'https' && ! empty($parts['host'])
            && ! isset($parts['user']) && ! isset($parts['pass']) && ! isset($parts['fragment']);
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
