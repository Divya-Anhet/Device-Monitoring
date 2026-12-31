<?php

namespace App\Services;

use App\Models\AndroidManagementEnrollment;
use App\Models\Device;
use App\Models\DeviceCommand;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class AndroidPolicySync
{
    public const COMMAND = 'android_policy_sync';

    public const DEFAULTS = ['disable_camera' => false, 'block_unknown_sources' => false];

    public function version(AndroidManagementEnrollment $enrollment): ?object
    {
        $assignment = DB::table('android_policy_devices')->where('device_id', $enrollment->device_id)->first();
        $groupPolicy = $assignment?->group_id
            ? DB::table('android_policy_groups')->where('organization_id', $enrollment->organization_id)
                ->where('id', $assignment->group_id)->value('policy_id')
            : null;
        $policy = $assignment?->policy_id ?? $groupPolicy;

        return $policy ? DB::table('android_policy_versions as v')
            ->join('android_policies as p', 'p.id', '=', 'v.policy_id')
            ->where('p.organization_id', $enrollment->organization_id)->where('p.id', $policy)
            ->orderByDesc('v.version')->first(['v.*']) : null;
    }

    public function supports(AndroidManagementEnrollment $enrollment): bool
    {
        $capability = $enrollment->capabilities ?? [];

        return $enrollment->state === 'enrolled' && ($capability['sdk_int'] ?? 0) >= 31
            && ($capability['device_owner'] ?? false) === true
            && ($capability['device_admin_active'] ?? false) === true;
    }

    public function latest(int $deviceId): ?DeviceCommand
    {
        return DeviceCommand::where('device_id', $deviceId)->where('type', self::COMMAND)->latest('id')->first();
    }

    public function matches(?DeviceCommand $command, ?object $version): bool
    {
        return $command && ($command->payload['version_id'] ?? null) === $version?->id;
    }

    public function queue(AndroidManagementEnrollment $enrollment, ?object $version, int $userId, ?array $settings = null): DeviceCommand
    {
        return DeviceCommand::create([
            'device_id' => $enrollment->device_id, 'issued_by' => $userId,
            'type' => self::COMMAND, 'status' => 'pending',
            'payload' => [
                'version_id' => $version?->id, 'version' => $version?->version,
                'settings' => $settings ?? AndroidPolicySettings::snapshot($version, false, $enrollment->organization_id),
            ],
        ]);
    }

    public function sync(Device $device, bool $extended = false, bool $experience = false, bool $installedKiosk = false): ?array
    {
        return $this->withDevice($device, function (AndroidManagementEnrollment $enrollment) use ($extended, $experience, $installedKiosk) {
            $version = $this->version($enrollment);
            $command = $this->latest($enrollment->device_id);
            if (! $version && ! $command) {
                return null;
            }
            $stored = $version ? json_decode($version->settings, true, flags: JSON_THROW_ON_ERROR) : [];
            $previous = $command?->payload['settings'] ?? [];
            if (! $extended && (array_diff_key($stored, self::DEFAULTS) || array_diff_key($previous, self::DEFAULTS))) {
                return null;
            }
            if (! $experience && (array_intersect_key($stored, AndroidExperienceSettings::DEFAULTS)
                || array_intersect_key($previous, AndroidExperienceSettings::DEFAULTS))) {
                return null;
            }
            if (! $installedKiosk && (($stored['app_mode'] ?? null) === 'strict_allowlist' || ! empty($stored['app_inventory']))) {
                return null;
            }
            $settings = AndroidPolicySettings::snapshot($version, $extended, $enrollment->organization_id, $enrollment);
            if ($experience) {
                $selected = $stored['kiosk']['selection'] ?? null;
                if ($selected && ! $installedKiosk) {
                    return null;
                }
                $resolved = $selected ? AndroidKioskApplications::resolve($selected, $enrollment) : null;
                $settings += AndroidExperienceSettings::enrich($stored, $enrollment->organization_id, $resolved);
                $requested = $stored['runtime_permissions'] ?? [];
                $delivered = $settings['runtime_permissions'];
                $settings['trust_failures'] = array_values(array_unique(array_diff(
                    array_column($requested, 'package'), array_column($delivered, 'package')
                )));
            }
            $packages = array_diff($stored['app_packages'] ?? [], array_keys($stored['app_inventory'] ?? []));
            if ($packages && ($stored['app_mode'] ?? 'none') !== 'none') {
                $trusted = AndroidKioskApplications::catalog($enrollment->organization_id, $packages)
                    ->filter(fn ($app) => AndroidSignerTrust::trusted($enrollment->organization_id, $app->signer_sha256));
                $settings['trust_failures'] = array_values(array_unique([
                    ...($settings['trust_failures'] ?? []), ...array_diff($packages, $trusted->keys()->all()),
                ]));
            }
            $previousResult = $command?->result_message ? json_decode($command->result_message, true) : null;
            $waitingForUnlock = $command?->status === 'failed'
                && in_array('kiosk:waiting_for_unlock', $previousResult['errors'] ?? [], true)
                && ($command->completed_at?->lte(now()->subSeconds(5)) ?? true);
            if (! $this->matches($command, $version) || $settings != $previous
                || $waitingForUnlock
                || (isset($settings['app_inventory_policy']) && $command->status === 'failed'
                    && $command->completed_at?->lte(now()->subMinute()))
                || ($command->status === 'success' && $command->completed_at->lte(now()->subMinutes(($settings['kiosk']['mode'] ?? 'off') === 'off' && ! isset($settings['app_inventory_policy']) ? 15 : 1)))) {
                if ($command && in_array($command->status, ['pending', 'sent'], true)) {
                    $command->update([
                        'status' => 'failed', 'result_message' => '{"reason":"superseded"}', 'completed_at' => now(),
                    ]);
                }
                $command = $this->queue($enrollment, $version, $version?->created_by ?? $command->issued_by, $settings);
            }
            if (! in_array($command->status, ['pending', 'sent'], true)) {
                return null;
            }
            if ($command->status === 'pending') {
                $command->update(['status' => 'sent', 'sent_at' => now()]);
            }

            return ['id' => $command->id] + $command->payload;
        });
    }

    public function report(Device $device, int $id, array $observed, bool $failed, array $errors = []): void
    {
        $this->withDevice($device, function (AndroidManagementEnrollment $enrollment) use ($device, $id, $observed, $failed, $errors) {
            $command = DeviceCommand::where('device_id', $enrollment->device_id)
                ->where('type', self::COMMAND)->findOrFail($id);
            abort_unless($this->latest($enrollment->device_id)?->id === $command->id
                && $this->matches($command, $this->version($enrollment)), 409);

            if (in_array($command->status, ['success', 'failed'], true)) {
                return;
            }
            abort_unless($command->status === 'sent', 409);
            $settings = $command->payload['settings'];
            $same = ! $failed && empty($settings['trust_failures']);
            foreach ($settings as $key => $value) {
                $same = $same && match ($key) {
                    'trust_failures' => empty($value),
                    'app_rules', 'app_inventory_policy' => ($observed['application_rules_applied'] ?? false) === true,
                    'runtime_permissions' => ($observed['runtime_permissions_applied'] ?? false) === true,
                    'kiosk' => ($observed['kiosk_mode'] ?? null) === $value['mode'],
                    default => ($observed[$key] ?? null) === $value,
                };
            }
            if (($settings['disable_usb_data'] ?? false) && (($enrollment->capabilities['usb_data_signaling'] ?? null) === false)) {
                $same = false;
                if (! in_array('disable_usb_data:hardware_unsupported', $errors, true)) {
                    $errors[] = 'disable_usb_data:hardware_unsupported';
                }
            }
            foreach ($settings['trust_failures'] ?? [] as $package) {
                $errors[] = $package.':signer_not_trusted';
            }
            $command->update([
                'status' => $same ? 'success' : 'failed',
                'result_message' => json_encode(['observed' => $observed, 'operation_failed' => $failed] + ($errors ? ['errors' => $errors] : []), JSON_THROW_ON_ERROR),
                'completed_at' => now(),
            ]);
            $kioskAudit = isset($settings['kiosk']) ? [
                'device_id' => $device->id, 'device_uid' => $device->device_uid,
                'policy_version' => $command->payload['version'] ?? null, 'desired_kiosk_mode' => $settings['kiosk']['mode'],
                'observed_kiosk_mode' => $observed['kiosk_mode'] ?? null,
                'kiosk_applications' => array_map(fn ($app) => [
                    'package' => $app['package'], 'source' => $app['source'] ?? 'catalog',
                    'availability' => $app['availability'] ?? 'inventory_not_required',
                ], $settings['kiosk']['packages'] ?? []),
                'errors' => $errors,
            ] : [];
            AuditLogger::log('android_policy.result', $command, [
                'organization_id' => $enrollment->organization_id, 'applied' => $same,
            ] + $kioskAudit);
        });
    }

    public function complianceFor(AndroidManagementEnrollment $enrollment): array
    {
        return $this->compliance(
            $enrollment,
            DB::table('android_policy_devices')->where('device_id', $enrollment->device_id)->first(),
            $this->version($enrollment),
            $this->latest($enrollment->device_id),
            DB::table('android_kiosk_recoveries')->where('device_id', $enrollment->device_id)->first(),
        );
    }

    /** Load the compliance dependencies once per bounded device batch. */
    public function complianceBatch(Collection $enrollments): Collection
    {
        $ids = $enrollments->pluck('device_id');
        $assignments = DB::table('android_policy_devices')->whereIn('device_id', $ids)->get()->keyBy('device_id');
        $groups = DB::table('android_policy_groups')->whereIn('id', $assignments->pluck('group_id')->filter())->get()->keyBy('id');
        $assigned = $enrollments->mapWithKeys(function (AndroidManagementEnrollment $enrollment) use ($assignments, $groups) {
            $assignment = $assignments->get($enrollment->device_id);
            $group = $groups->get($assignment?->group_id);
            $groupPolicy = $group?->organization_id === $enrollment->organization_id ? $group->policy_id : null;

            return [$enrollment->device_id => $assignment?->policy_id ?? $groupPolicy];
        });
        $versions = DB::table('android_policy_versions as version')
            ->join('android_policies as policy', 'policy.id', '=', 'version.policy_id')
            ->joinSub(DB::table('android_policy_versions')->whereIn('policy_id', $assigned->filter()->unique())
                ->selectRaw('policy_id, MAX(version) as latest')->groupBy('policy_id'), 'head', function ($join) {
                    $join->on('version.policy_id', '=', 'head.policy_id')->on('version.version', '=', 'head.latest');
                })
            ->get(['version.*', 'policy.organization_id'])->keyBy('policy_id');
        $commands = DeviceCommand::whereIn('id', DB::table('device_commands')->where('type', self::COMMAND)
            ->whereIn('device_id', $ids)->selectRaw('MAX(id)')->groupBy('device_id'))->get()->keyBy('device_id');
        $recoveries = DB::table('android_kiosk_recoveries')->whereIn('device_id', $ids)->get()->keyBy('device_id');

        return $enrollments->map(function (AndroidManagementEnrollment $enrollment) use ($assigned, $assignments, $versions, $commands, $recoveries) {
            $id = $enrollment->device_id;
            $version = $versions->get($assigned->get($id));
            if ($version?->organization_id !== $enrollment->organization_id) {
                $version = null;
            }

            return $this->compliance($enrollment, $assignments->get($id), $version, $commands->get($id), $recoveries->get($id));
        });
    }

    private function compliance(AndroidManagementEnrollment $enrollment, ?object $assignment, ?object $version, ?DeviceCommand $command, ?object $recovery): array
    {
        $current = $this->matches($command, $version);
        $online = $enrollment->reported_at?->gt(now()->subMinutes(5)) ?? false;
        $exit = ($version && $recovery && (int) $recovery->exited_version_id === (int) $version->id) ? $recovery : null;
        $leaseMatches = $version && (int) $recovery?->lease_version_id === (int) $version->id;
        $leaseExpiresAt = $leaseMatches && $recovery->lease_expires_at
            ? \Illuminate\Support\Carbon::parse($recovery->lease_expires_at) : null;
        $leaseIssuedAt = $leaseMatches && $recovery->lease_issued_at
            ? \Illuminate\Support\Carbon::parse($recovery->lease_issued_at) : null;
        $leaseStatus = match (true) {
            ! $recovery => 'not_issued',
            $exit !== null => 'exited',
            $leaseExpiresAt === null => 'not_issued',
            $leaseExpiresAt->isFuture() => 'issued',
            default => 'expired',
        };
        $desired = $version ? json_decode($version->settings, true, flags: JSON_THROW_ON_ERROR) : [];
        $requiresUpdate = (($desired['app_mode'] ?? null) === 'strict_allowlist' || ! empty($desired['app_inventory'])
            || ! empty($desired['kiosk']['selection'])) && empty($enrollment->capabilities['managed_app_policy_v2']);
        $desiredMode = $desired['kiosk']['mode'] ?? 'off';
        $lastResult = $command?->result_message ? json_decode($command->result_message, true) : null;
        $observedMode = $current ? ($lastResult['observed']['kiosk_mode'] ?? null) : null;
        $fresh = $online && $current && ($command?->completed_at?->gt(now()->subMinutes(2)) ?? false);
        $waitingForUnlock = $current && $command?->status === 'failed' && $desiredMode !== 'off'
            && in_array('kiosk:waiting_for_unlock', $lastResult['errors'] ?? [], true);

        $status = match (true) {
            ! $version && ! $command => 'unassigned',
            ! $this->supports($enrollment) || ! $enrollment->device?->isEnrolled() => 'unsupported',
            ! $online => 'offline',
            $requiresUpdate => 'agent_update_required',
            $exit?->exit_confirmed_at !== null => 'kiosk_exited',
            $exit !== null => 'kiosk_deactivation_pending',
            $waitingForUnlock => 'waiting_for_unlock',
            ! $current || $command->status === 'pending' => 'pending',
            $command->status === 'success' && $command->completed_at?->lte(now()->subMinutes(20)) => 'stale_enforcement',
            $command->status === 'success' => 'compliant',
            $command->status === 'failed' => 'noncompliant',
            default => 'dispatched',
        };

        $enforcement = match (true) {
            $exit?->exit_confirmed_at !== null => 'exited',
            ! $this->supports($enrollment) || ! $online => 'unknown_or_stale',
            $exit !== null => 'deactivation_pending',
            $waitingForUnlock => 'waiting_for_device_unlock',
            $current && $command->status === 'failed' => $fresh ? 'failed' : 'unknown_or_stale',
            $desiredMode === 'off' && $fresh && $command->status === 'success' =>
                $observedMode === 'off' ? 'off_confirmed' : 'not_requested',
            $desiredMode === 'off' => ($version?->restored_from_version || $current && $command?->status === 'sent') ? 'awaiting_confirmation' : 'not_requested',
            $leaseStatus === 'expired' => 'unknown_or_stale',
            $fresh && $leaseStatus === 'issued' && $command->status === 'success' && $observedMode === $desiredMode => 'confirmed',
            $current && $command->status === 'success' => 'unknown_or_stale',
            default => 'awaiting_confirmation',
        };
        $mode = match ($enforcement) {
            'confirmed' => $observedMode,
            'exited', 'off_confirmed' => 'off',
            default => null,
        };
        $caps = $enrollment->capabilities ?? [];
        $usbSignaling = array_key_exists('usb_data_signaling', $caps) ? (bool) $caps['usb_data_signaling'] : null;
        $sensorGrants = array_key_exists('sensor_permission_grants', $caps) ? (bool) $caps['sensor_permission_grants'] : null;

        return [
            'device_id' => $enrollment->device_id, 'device_uid' => $enrollment->device?->device_uid,
            'device_name' => $enrollment->device?->name, 'organization_id' => $enrollment->organization_id,
            'group_id' => $assignment?->group_id, 'direct_policy_id' => $assignment?->policy_id,
            'desired_version' => $version?->version, 'desired_policy_id' => $version?->policy_id,
            'online' => $online, 'status' => $status, 'last_seen' => $enrollment->reported_at,
            'command_id' => $command?->id, 'last_result_at' => $command?->completed_at,
            'last_result' => $lastResult,
            'capabilities' => [
                'usb_data_signaling' => $usbSignaling,
                'sensor_permission_grants' => $sensorGrants,
            ],
            'usb_data_unsupported' => ($desired['disable_usb_data'] ?? false) && $usbSignaling === false,
            'rollback_status' => $version?->restored_from_version === null ? null
                : ($current && $command->status === 'success' ? 'completed'
                    : ($current && $command->status === 'failed' ? 'failed' : 'pending')),
            'kiosk_enforcement' => [
                'status' => $enforcement, 'mode' => $mode, 'desired_mode' => $desiredMode,
                'applications' => $desiredMode === 'off' ? [] : (
                    isset($desired['kiosk']['selection'])
                        ? array_map(fn ($item) => array_intersect_key($item, array_flip(['package', 'source', 'availability'])),
                            AndroidKioskApplications::resolve($desired['kiosk']['selection'], $enrollment))
                        : array_map(fn ($package) => ['package' => $package, 'source' => 'catalog', 'availability' => 'inventory_not_required'],
                            $desired['kiosk']['packages'] ?? [])
                ),
                'last_verified_at' => $fresh && $observedMode !== null ? $command->completed_at?->toIso8601String() : null,
            ],
            'kiosk_lease' => [
                'recovery_issued' => $recovery !== null,
                'status' => $leaseStatus,
                'lease_issued_at' => $leaseIssuedAt?->toIso8601String(),
                'lease_expires_at' => $leaseExpiresAt?->toIso8601String(),
                'policy_window_expires_at' => $version ? \Illuminate\Support\Carbon::parse($version->created_at)->addDay()->toIso8601String() : null,
            ],
        ];
    }

    public function lockOrganization(string $organization, bool $writeFirst = false): void
    {
        $row = DB::table('android_management_organizations')->where('id', $organization);
        if ($writeFirst && DB::getDriverName() === 'sqlite') {
            // SQLite ignores SELECT FOR UPDATE. Claim the writer before reading the policy head.
            $row->update(['id' => DB::raw('id')]);

            return;
        }

        $row->lockForUpdate()->first();
    }

    public function withDevice(Device $device, callable $callback): mixed
    {
        return DB::transaction(function () use ($device, $callback) {
            $current = Device::lockForUpdate()->findOrFail($device->id);
            abort_unless($current->isEnrolled() && $current->api_token_hash === $device->api_token_hash, 401);
            $enrollment = AndroidManagementEnrollment::findOrFail($device->id);
            abort_unless($current->platform === 'android' && $this->supports($enrollment)
                && $enrollment->reported_at?->gt(now()->subMinutes(5)), 403);
            $this->lockOrganization($enrollment->organization_id);

            return $callback($enrollment);
        }, 3);
    }
}

