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

    public static function validate(Request $request, string $organization, array $previousKiosk = [], array $previousAppInventory = []): array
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
                'app_mode' => ['sometimes', Rule::in(['none', 'allowlist', 'strict_allowlist', 'blocklist'])],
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
            'settings.kiosk.packages.*' => ['string', 'distinct', 'max:191', 'regex:'.AndroidKioskApplications::PACKAGE],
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
        $inventory = $request->validate([
            'app_inventory_device' => ['nullable', 'integer', 'min:1'],
            'app_inventory_group' => ['nullable', 'integer', 'min:1'],
            'app_inventory_packages' => ['sometimes', 'array', 'list', 'max:50'],
            'app_inventory_packages.*' => ['string', 'distinct', 'max:191', 'regex:'.AndroidKioskApplications::PACKAGE],
        ]);
        $selectedInventory = $inventory['app_inventory_packages'] ?? [];
        abort_if($selectedInventory !== [] && ! config('android_management.enterprise_apps_enabled'), 404);
        if ($selectedInventory !== []) {
            $targets = AndroidKioskApplications::targets($organization, $inventory['app_inventory_device'] ?? null,
                $inventory['app_inventory_group'] ?? null);
            if ($targets->isEmpty()) {
                throw ValidationException::withMessages(['settings.app_packages' => 'Choose an inventory target for installed applications.']);
            }
            $data['settings']['app_inventory'] = AndroidKioskApplications::pin($selectedInventory, $selectedInventory, $targets, $organization);
            $data['settings']['app_packages'] = array_values(array_unique([...$packages, ...$selectedInventory]));
        }
        if ($selectedInventory === [] && ! $request->boolean('app_inventory_choices_present')) {
            $retained = array_intersect_key($previousAppInventory, array_flip($packages));
            if ($retained) {
                $data['settings']['app_inventory'] = $retained;
                $packages = array_values(array_diff($packages, array_keys($retained)));
            }
        }
        if ($packages !== [] && ManagedApp::where('organization_id', $organization)
            ->whereIn('package_id', $packages)->distinct()->count('package_id') !== count($packages)) {
            throw ValidationException::withMessages(['settings.app_packages' => 'Use packages approved for this organization.']);
        }

        $kiosk = $data['settings']['kiosk'] ?? null;
        $selection = $request->validate([
            'kiosk_inventory_device' => ['nullable', 'integer', 'min:1'],
            'kiosk_inventory_group' => ['nullable', 'integer', 'min:1'],
            'kiosk_installed' => ['sometimes', 'array', 'list', 'max:8'],
            'kiosk_installed.*' => ['string', 'distinct', 'max:191', 'regex:'.AndroidKioskApplications::PACKAGE],
        ]);
        $installed = $selection['kiosk_installed'] ?? [];
        if ($installed !== []) {
            if (! $kiosk || array_diff($installed, $kiosk['packages'])) {
                throw ValidationException::withMessages(['settings.kiosk' => 'Choose installed applications explicitly from the kiosk selection.']);
            }
            $targets = AndroidKioskApplications::targets($organization, $selection['kiosk_inventory_device'] ?? null,
                $selection['kiosk_inventory_group'] ?? null);
            if ($targets->isEmpty()) {
                throw ValidationException::withMessages(['settings.kiosk' => 'Choose a device or a group with eligible inventory.']);
            }
            AndroidExperienceSettings::validate($data['settings'], $organization, $installed);
            $data['settings']['kiosk']['selection'] = AndroidKioskApplications::pin($kiosk['packages'], $installed, $targets, $organization);
        } elseif ($kiosk && $kiosk['mode'] !== 'off' && ! $request->boolean('kiosk_choices_present')
            && isset($previousKiosk['selection']) && $kiosk['packages'] === $previousKiosk['packages']) {
            $installed = array_keys(array_filter($previousKiosk['selection'], fn ($entry) => $entry['source'] === 'installed'));
            AndroidExperienceSettings::validate($data['settings'], $organization, $installed);
            $data['settings']['kiosk']['selection'] = $previousKiosk['selection'];
        } else {
            AndroidExperienceSettings::validate($data['settings'], $organization);
        }

        return $data;
    }

    public static function snapshot(?object $version, bool $extended, string $organization, ?\App\Models\AndroidManagementEnrollment $device = null): array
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
                if (! AndroidSignerTrust::trusted($organization, $app->signer_sha256)) {
                    continue;
                }
                $inList = in_array($app->package_id, $selected, true);
                $base['app_rules'][] = [
                    'package_id' => $app->package_id, 'signer_sha256' => $app->signer_sha256,
                    'suspend' => in_array($mode, ['allowlist', 'strict_allowlist'], true) ? ! $inList : $inList,
                ];
            }
        }

        if ($device && ($mode === 'strict_allowlist' || ! empty($settings['app_inventory']))) {
            $base['app_inventory_policy'] = [
                'strict' => $mode === 'strict_allowlist',
                'approved' => array_values(array_map(fn ($rule) => [
                    'package' => $rule['package_id'], 'signer' => $rule['signer_sha256'],
                ], array_filter($base['app_rules'], fn ($rule) => ! $rule['suspend']))),
                'installed' => $mode === 'none' ? [] : AndroidKioskApplications::resolve($settings['app_inventory'] ?? [], $device),
                'suspend_installed' => $mode === 'blocklist',
            ];
        }

        return $base;
    }
}

