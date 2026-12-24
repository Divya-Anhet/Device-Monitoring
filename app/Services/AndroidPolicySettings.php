<?php

namespace App\Services;

use App\Models\ManagedApp;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AndroidPolicySettings
{
    public const SECURITY = [
        'disable_screen_capture' => false,
        'disable_usb_data' => false,
        'restrict_bluetooth_config' => false,
        'restrict_wifi_config' => false,
        'restrict_app_install' => false,
        'restrict_app_uninstall' => false,
        'password_complexity' => 0,
        'max_screen_lock_seconds' => 0,
    ];

    public static function validate(Request $request, string $organization): array
    {
        $known = AndroidPolicySync::DEFAULTS;
        if (config('android_management.enterprise_apps_enabled')) {
            $known += self::SECURITY + ['app_mode' => 'none', 'app_packages' => []];
            if (config('android_management.experience_enabled')) {
                $known += AndroidExperienceSettings::DEFAULTS;
            }
        }
        $rules = ['name' => ['required', 'string', 'max:120'], 'settings' => ['required', 'array:'.implode(',', array_keys($known))]];
        foreach ($known as $key => $default) {
            $rules['settings.'.$key] = match ($key) {
                'password_complexity' => ['sometimes', 'integer', Rule::in([0, 65536, 196608])],
                'max_screen_lock_seconds' => ['sometimes', 'integer', Rule::in([0, 30, 60, 300, 900, 1800])],
                'runtime_permissions' => ['sometimes', 'array', 'list', 'max:40'],
                'kiosk' => ['sometimes', 'array:mode,packages,features', 'required_array_keys:mode,packages,features'],
                'app_mode' => ['sometimes', Rule::in(['none', 'allowlist', 'blocklist'])],
                'app_packages' => ['sometimes', 'array', 'max:50'],
                default => [array_key_exists($key, AndroidPolicySync::DEFAULTS) ? 'required' : 'sometimes', 'boolean'],
            };
        }
        $rules['settings.app_packages.*'] = ['string', 'distinct', 'max:191'];
        $rules += [
            'settings.runtime_permissions.*' => ['array:package,permission,state', 'required_array_keys:package,permission,state'],
            'settings.runtime_permissions.*.package' => ['required', 'string', 'max:191'],
            'settings.runtime_permissions.*.permission' => ['required', Rule::in(array_keys(AndroidExperienceSettings::PERMISSIONS))],
            'settings.runtime_permissions.*.state' => ['required', Rule::in(['grant', 'deny', 'default'])],
            'settings.kiosk.mode' => ['required_with:settings.kiosk', Rule::in(['off', 'single', 'multi'])],
            'settings.kiosk.packages' => ['array', 'list', 'max:8'],
            'settings.kiosk.packages.*' => ['string', 'distinct', 'max:191'],
            'settings.kiosk.features' => ['array', 'list', 'max:4'],
            'settings.kiosk.features.*' => ['distinct', Rule::in(AndroidExperienceSettings::FEATURES)],
        ];
        $data = $request->validate($rules);
        foreach ($data['settings'] as $key => $value) {
            $data['settings'][$key] = match (true) {
                is_int($known[$key]) => (int) $value,
                is_bool($known[$key]) => (bool) $value,
                default => $value,
            };
        }
        $packages = $data['settings']['app_packages'] ?? [];
        if ($packages !== [] && ManagedApp::where('organization_id', $organization)
            ->whereIn('package_id', $packages)->distinct()->count('package_id') !== count($packages)) {
            throw ValidationException::withMessages(['settings.app_packages' => 'Use packages approved for this organization.']);
        }

        AndroidExperienceSettings::validate($data['settings'], $organization);

        return $data;
    }

    public static function snapshot(?object $version, bool $extended, string $organization): array
    {
        $settings = $version ? json_decode($version->settings, true, flags: JSON_THROW_ON_ERROR) : AndroidPolicySync::DEFAULTS;
        if (! $extended) {
            return array_intersect_key($settings, AndroidPolicySync::DEFAULTS);
        }

        $mode = $settings['app_mode'] ?? 'none';
        $selected = $settings['app_packages'] ?? [];
        $base = array_intersect_key($settings, AndroidPolicySync::DEFAULTS + self::SECURITY)
            + AndroidPolicySync::DEFAULTS + self::SECURITY;
        $base['app_rules'] = [];
        if ($mode !== 'none') {
            $catalog = ManagedApp::where('organization_id', $organization)->orderByDesc('version_code')->get()
                ->unique('package_id');
            foreach ($catalog as $app) {
                $inList = in_array($app->package_id, $selected, true);
                $base['app_rules'][] = [
                    'package_id' => $app->package_id, 'signer_sha256' => $app->signer_sha256,
                    'suspend' => $mode === 'allowlist' ? ! $inList : $inList,
                ];
            }
        }

        return $base;
    }
}

