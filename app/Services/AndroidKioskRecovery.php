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
            $stored->update(['recovery_hash' => hash('sha256', $code), 'updated_at' => now()]);
        } else {
            DB::table('android_kiosk_recoveries')->insert([
                'device_id' => $enrollment->device_id, 'recovery_hash' => hash('sha256', $code),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        AuditLogger::log('android_policy.kiosk_recovery_issued', $enrollment->device, [
            'organization_id' => $enrollment->organization_id,
        ]);

        return $code;
    }

    public function authorization(AndroidManagementEnrollment $enrollment): ?array
    {
        $version = $this->policies->version($enrollment);
        if (! $version || Carbon::parse($version->created_at)->lte(now()->subDay())) {
            return null;
        }
        $settings = json_decode($version->settings, true, flags: JSON_THROW_ON_ERROR);
        if (($settings['kiosk']['mode'] ?? 'off') === 'off') {
            return null;
        }
        $recovery = DB::table('android_kiosk_recoveries')->where('device_id', $enrollment->device_id)->first();
        if (! $recovery || (int) $recovery->exited_version_id === (int) $version->id) {
            return null;
        }

        $now = now();
        $ends = Carbon::parse($version->created_at)->addDay();
        $seconds = min(300, (int) $now->diffInSeconds($ends, false));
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

        return ['version_id' => (int) $version->id, 'recovery_hash' => $recovery->recovery_hash, 'lease_seconds' => $seconds];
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

