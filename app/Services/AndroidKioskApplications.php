<?php

namespace App\Services;

use App\Models\AndroidManagementEnrollment;
use App\Models\DeviceInstalledApplication;
use App\Models\ManagedApp;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AndroidKioskApplications
{
    public const PACKAGE = '/\A[A-Za-z][A-Za-z0-9_]*(?:\.[A-Za-z][A-Za-z0-9_]*)+\z/D';

    public const SYSTEM_APPS = [
        'com.android.calculator2', 'com.google.android.calculator',
        'com.android.deskclock', 'com.google.android.deskclock',
        'com.android.camera2', 'com.android.gallery3d',
    ];

    public static function targets(string $organization, ?int $device, ?int $group): Collection
    {
        abort_if($device !== null && $group !== null, 422);
        if ($device === null && $group === null) {
            return collect();
        }
        $query = AndroidManagementEnrollment::where('organization_id', $organization)->with('device');
        if ($device !== null) {
            return collect([$query->findOrFail($device)]);
        }
        abort_unless(DB::table('android_policy_groups')->where('organization_id', $organization)->where('id', $group)->exists(), 404);
        $targets = $query->whereIn('device_id', DB::table('android_policy_devices')->where('group_id', $group)->select('device_id'))
            ->orderBy('device_id')->limit(201)->get();
        abort_if($targets->count() > 200, 422, 'Select a group with up to 200 devices.');

        return $targets;
    }

    public static function catalog(string $organization, ?array $packages = null): Collection
    {
        return ManagedApp::where('organization_id', $organization)->whereNotNull('signer_sha256')
            ->when($packages !== null, fn ($query) => $query->whereIn('package_id', $packages))
            ->orderByDesc('version_code')->get()->unique('package_id')->keyBy('package_id');
    }

    public static function inventory(Collection $devices, ?array $packages = null): Collection
    {
        return DeviceInstalledApplication::whereIn('device_id', $devices->pluck('device_id'))
            ->whereNotNull('package_id')
            ->when($packages !== null, fn ($query) => $query->whereIn('package_id', $packages))
            ->orderBy('name')->get()->groupBy('package_id');
    }

    public static function reason(AndroidManagementEnrollment $device, ?DeviceInstalledApplication $app, ?Collection $signerDecisions = null): ?string
    {
        if (! app(AndroidPolicySync::class)->supports($device) || $device->device?->platform !== 'android' || ! $device->device?->isEnrolled()) {
            return 'unsupported_device';
        }
        if (! $app) {
            return 'missing_application';
        }
        if (! $app->updated_at || $app->updated_at->isFuture() || $app->updated_at->lte(now()->subMinutes(30))) {
            return 'stale_inventory';
        }
        $evidence = $app->kiosk_identity;
        if (! is_array($evidence)) {
            return 'inventory_metadata_unavailable';
        }
        $name = $app->package_id;
        $system = (bool) ($evidence['system'] ?? false);
        if (! preg_match(self::PACKAGE, $name) || ManagedApp::isProtectedAgentPackage($name) || $name === 'com.carriez.flutter_hbb'
            || (($system || str_starts_with($name, 'com.android.') || str_starts_with($name, 'com.google.android.'))
                && ! in_array($name, self::SYSTEM_APPS, true))) {
            return 'protected_application';
        }
        if ($app->version_code === null || ! preg_match('/\A[0-9a-f]{64}\z/D', $evidence['signer'] ?? '')) {
            return 'application_identity_unavailable';
        }
        if ($signerDecisions?->get($evidence['signer']) === false) {
            return 'signer_revoked';
        }
        if (! ($evidence['eligible'] ?? false)) {
            return 'disabled_suspended_or_unlaunchable';
        }

        return null;
    }

    public static function pin(array $packages, array $installed, Collection $targets, string $organization): array
    {
        $inventory = self::inventory($targets, $installed);
        $signerDecisions = $installed === [] ? collect() : AndroidSignerTrust::decisions($organization);
        $catalog = self::catalog($organization, array_values(array_diff($packages, $installed)));
        $result = [];
        foreach ($packages as $name) {
            if (in_array($name, $installed, true)) {
                $identities = [];
                foreach ($targets as $device) {
                    $rows = $inventory->get($name, collect())->where('device_id', $device->device_id);
                    $app = $rows->count() === 1 ? $rows->first() : null;
                    $failure = self::reason($device, $app, $signerDecisions);
                    if ($failure !== null) {
                        throw ValidationException::withMessages(['settings.kiosk' => "$name is unavailable on device #{$device->device_id} ($failure)."]);
                    }
                    $identities[$device->device_id] = ['signer' => $app->kiosk_identity['signer'], 'version_code' => (int) $app->version_code];
                }
                if (count(array_unique(array_column($identities, 'signer'))) !== 1) {
                    throw ValidationException::withMessages(['settings.kiosk' => "$name has different signing identities across the selected devices."]);
                }
                $result[$name] = ['source' => 'installed', 'devices' => $identities];
            } else {
                $app = $catalog->get($name);
                if (! $app || ! $app->apk_path || $app->version_code === null) {
                    throw ValidationException::withMessages(['settings.kiosk' => "$name requires an approved organization catalog package."]);
                }
                $result[$name] = ['source' => 'catalog', 'app_id' => $app->id,
                    'signer' => $app->signer_sha256, 'version_code' => (int) $app->version_code];
            }
        }

        return $result;
    }

    public static function resolve(array $selection, AndroidManagementEnrollment $device): array
    {
        $inventory = self::inventory(collect([$device]), array_keys($selection));
        $catalogIds = collect($selection)->pluck('app_id')->filter();
        $catalog = ManagedApp::where('organization_id', $device->organization_id)->whereIn('id', $catalogIds)->get()->keyBy('id');
        $result = [];
        foreach ($selection as $name => $entry) {
            $source = $entry['source'];
            $identity = $source === 'installed' ? ($entry['devices'][$device->device_id] ?? null) : $entry;
            $rows = $inventory->get($name, collect());
            $app = $rows->count() === 1 ? $rows->first() : null;
            $reason = self::reason($device, $app);
            if ($source === 'catalog' && $reason === 'missing_application') {
                $reason = 'deployment_required';
            }
            if ($identity === null) {
                $reason = 'device_not_authorized_for_application';
            } elseif ($source === 'installed' && AndroidSignerTrust::decisions($device->organization_id)->get($identity['signer']) === false) {
                $reason = 'signer_revoked';
            } elseif ($source === 'catalog' && ! self::catalogMatches($catalog->get($entry['app_id']), $name, $entry, $device->organization_id)) {
                $reason = 'catalog_approval_changed';
            } elseif ($reason === null && ($app->kiosk_identity['signer'] !== $identity['signer']
                || (int) $app->version_code !== $identity['version_code'])) {
                $reason = 'application_identity_changed';
            }

            $result[] = ['package' => $name, 'source' => $source, 'signer' => $identity['signer'] ?? null,
                'version_code' => $identity['version_code'] ?? null, 'availability' => $reason ?? 'ready'];
        }

        return $result;
    }

    private static function catalogMatches(?ManagedApp $app, string $name, array $pin, string $organization): bool
    {
        return $app && $app->apk_path && $app->package_id === $name && $app->signer_sha256 === $pin['signer']
            && (int) $app->version_code === $pin['version_code'] && AndroidSignerTrust::trusted($organization, $pin['signer']);
    }
}
