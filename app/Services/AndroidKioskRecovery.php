<?php

namespace App\Services;

use App\Models\AndroidManagementEnrollment;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class AndroidKioskRecovery
{
    public function __construct(private AndroidPolicySync $policies) {}

    public function issue(AndroidManagementEnrollment $enrollment): string
    {
        $code = bin2hex(random_bytes(16));
        $stored = DB::table('android_kiosk_recoveries')->where('device_id', $enrollment->device_id);
        if ($stored->exists()) {
            $stored->update(['recovery_hash' => hash('sha256', $code), 'recovery_expires_at' => now()->addDay(), 'updated_at' => now()]);
        } else {
            DB::table('android_kiosk_recoveries')->insert([
                'device_id' => $enrollment->device_id, 'recovery_hash' => hash('sha256', $code), 'recovery_expires_at' => now()->addDay(),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        AuditLogger::log('android_policy.kiosk_recovery_issued', $enrollment->device, [
            'organization_id' => $enrollment->organization_id,
            'recovery_expires_at' => now()->addDay()->toIso8601String(),
        ]);

        return $code;
    }

    public function authorization(AndroidManagementEnrollment $enrollment, bool $installedKiosk = false, bool $continuity = false): ?array
    {
        $version = $this->policies->version($enrollment);
        if (! $version || (! $continuity && Carbon::parse($version->created_at)->lte(now()->subDay()))) {
            return null;
        }
        $settings = json_decode($version->settings, true, flags: JSON_THROW_ON_ERROR);
        if (($settings['kiosk']['mode'] ?? 'off') === 'off') {
            return null;
        }
        if (! $installedKiosk && (($settings['app_mode'] ?? null) === 'strict_allowlist' || ! empty($settings['app_inventory']))) {
            return null;
        }
        $selection = $settings['kiosk']['selection'] ?? null;
        if ($selection && (! $installedKiosk || collect(AndroidKioskApplications::resolve($selection, $enrollment))
            ->contains(fn ($app) => $app['availability'] !== 'ready'))) {
            return null;
        }
        $packages = $settings['kiosk']['packages'] ?? [];
        if (! $selection && (collect($packages)->contains(fn ($package) => ! is_string($package))
            || collect(AndroidExperienceSettings::enrich($settings, $enrollment->organization_id)['kiosk']['packages'])
                ->contains(fn ($app) => empty($app['signer'])))) {
            return null;
        }
        $recovery = DB::table('android_kiosk_recoveries')->where('device_id', $enrollment->device_id)->first();
        if (! $recovery || (int) $recovery->exited_version_id === (int) $version->id) {
            return null;
        }

        $now = now();
        $legacyEnd = Carbon::parse($version->created_at)->addDay();
        $recoveryEnd = $recovery->recovery_expires_at ? Carbon::parse($recovery->recovery_expires_at)
            : Carbon::parse($recovery->created_at)->addDay();
        $ends = $continuity ? $recoveryEnd : $legacyEnd->min($recoveryEnd);
        $limit = $continuity ? min(1800, max(60, (int) config('android_management.kiosk_offline_seconds.'.$enrollment->organization_id, 1800))) : 300;
        $seconds = min($limit, (int) $now->diffInSeconds($ends, false));
        if ($seconds < 1) {
            return null;
        }

        DB::table('android_kiosk_recoveries')
            ->where('device_id', $enrollment->device_id)
            ->update([
                'lease_issued_at' => $now,
                'lease_expires_at' => $now->copy()->addSeconds($seconds),
                'lease_version_id' => $version->id,
                'updated_at' => $now,
            ]);

        return ['version_id' => (int) $version->id, 'recovery_hash' => $recovery->recovery_hash, 'lease_seconds' => $seconds]
            + ($continuity ? ['server_time' => $now->timestamp, 'recovery_expires_at' => $recoveryEnd->timestamp] : []);
    }

    public function recordExit(AndroidManagementEnrollment $enrollment, int $versionId, string $reason): void
    {
        $version = $this->policies->version($enrollment);
        if ((int) ($version?->id ?? 0) !== $versionId) {
            return;
        }
        $remote = $reason === 'remote_administrator';
        $updated = DB::table('android_kiosk_recoveries')->where('device_id', $enrollment->device_id)
            ->where(function ($query) use ($versionId, $remote) {
                $query->whereNull('exited_version_id')->orWhere('exited_version_id', '<>', $versionId);
                if (! $remote) {
                    $query->orWhereNull('exit_confirmed_at');
                }
            })
            ->update(['exited_version_id' => $versionId, 'exit_confirmed_at' => $remote ? null : now(), 'updated_at' => now()]);
        if ($updated) {
            AuditLogger::log($remote ? 'android_policy.kiosk_deactivation_requested' : 'android_policy.kiosk_exited', $enrollment->device, [
                'organization_id' => $enrollment->organization_id, 'version_id' => $versionId, 'reason' => $reason,
            ]);
        }
    }
}

