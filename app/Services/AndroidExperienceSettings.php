<?php

namespace App\Services;

use App\Models\ManagedApp;
use Illuminate\Validation\ValidationException;

class AndroidExperienceSettings
{
    public const PERMISSIONS = [
        'CAMERA' => 23, 'RECORD_AUDIO' => 23, 'ACCESS_COARSE_LOCATION' => 23,
        'ACCESS_FINE_LOCATION' => 23, 'READ_CONTACTS' => 23, 'WRITE_CONTACTS' => 23,
        'READ_PHONE_STATE' => 23, 'CALL_PHONE' => 23, 'READ_CALENDAR' => 23,
        'WRITE_CALENDAR' => 23, 'BLUETOOTH_SCAN' => 31, 'BLUETOOTH_CONNECT' => 31,
        'POST_NOTIFICATIONS' => 33,
    ];

    public const FEATURES = ['overview', 'notifications', 'system_info', 'global_actions'];

    public const DEFAULTS = [
        'runtime_permissions' => [],
        'kiosk' => ['mode' => 'off', 'packages' => [], 'features' => []],
    ];

    public static function validate(array $settings, string $organization): void
    {
        $permissions = $settings['runtime_permissions'] ?? [];
        $kiosk = $settings['kiosk'] ?? self::DEFAULTS['kiosk'];
        $seen = [];
        foreach ($permissions as $rule) {
            $identity = $rule['package'].':'.$rule['permission'];
            if (isset($seen[$identity])) {
                throw ValidationException::withMessages(['settings.runtime_permissions' => 'A package permission may only appear once.']);
            }
            $seen[$identity] = true;
            if ($rule['permission'] === 'CAMERA' && $rule['state'] === 'grant' && $settings['disable_camera']) {
                throw ValidationException::withMessages(['settings.runtime_permissions' => 'Camera cannot be granted while the device-wide camera policy disables it.']);
            }
        }
        $packages = $kiosk['packages'];
        $count = count($packages);
        if (match ($kiosk['mode']) {
            'off' => $count !== 0 || $kiosk['features'] !== [],
            'single' => $count !== 1 || in_array('overview', $kiosk['features'], true),
            'multi' => $count < 2,
        }) {
            throw ValidationException::withMessages(['settings.kiosk' => 'Select one app for single kiosk, two or more for multi kiosk, or clear the selection when off. Overview is multi-app only.']);
        }
        $catalogPackages = array_unique([...array_column($permissions, 'package'), ...$packages]);
        if (count($catalogPackages) !== ManagedApp::where('organization_id', $organization)->whereNotNull('signer_sha256')
            ->whereIn('package_id', $catalogPackages)->distinct()->count('package_id')) {
            throw ValidationException::withMessages(['settings.kiosk' => 'Permission and kiosk targets must be approved applications in this organization.']);
        }
        $allowed = $settings['app_packages'] ?? [];
        $mode = $settings['app_mode'] ?? 'none';
        foreach ($packages as $package) {
            if (($mode === 'blocklist' && in_array($package, $allowed, true))
                || ($mode === 'allowlist' && ! in_array($package, $allowed, true))) {
                throw ValidationException::withMessages(['settings.kiosk' => 'A kiosk application is blocked by the application policy.']);
            }
        }
    }

    public static function enrich(array $settings, string $organization): array
    {
        $requested = ($settings + self::DEFAULTS);
        $permissions = $requested['runtime_permissions'];
        $kiosk = $requested['kiosk'];
        $packages = array_unique([...array_column($permissions, 'package'), ...$kiosk['packages']]);
        $catalog = ManagedApp::where('organization_id', $organization)->whereIn('package_id', $packages)
            ->orderByDesc('version_code')->get()->unique('package_id')->keyBy('package_id');
        foreach ($permissions as &$rule) {
            $rule['signer'] = $catalog->get($rule['package'])?->signer_sha256;
            $rule['min_sdk'] = self::PERMISSIONS[$rule['permission']];
        }
        unset($rule);
        $kiosk['packages'] = array_map(fn ($name) => ['package' => $name, 'signer' => $catalog->get($name)?->signer_sha256], $kiosk['packages']);

        return ['runtime_permissions' => $permissions, 'kiosk' => $kiosk];
    }
}

