<?php

namespace App\Services\Emm;

use App\Models\EmmCommand;
use App\Models\EmmDevice;
use App\Models\EmmPolicy;
use App\Models\EmmPolicyAssignment;
use App\Models\EmmPolicyVersion;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;

class EmmService
{
    public function __construct(protected EmmProvider $provider) {}

    public function syncDevices(?User $actor = null): array
    {
        if (! config('emm.enabled', false)) {
            return ['ok' => false, 'synced' => 0, 'message' => 'EMM integration is disabled (EMM_ENABLED=false).'];
        }

        $res = $this->provider->listDevices();
        if (! $res['ok']) {
            return ['ok' => false, 'synced' => 0, 'message' => $res['message'] ?? 'Device sync failed.'];
        }

        $count = 0;
        foreach ($res['devices'] as $raw) {
            $externalId = (string) ($raw['device_id'] ?? $raw['resource_id'] ?? $raw['id'] ?? '');
            if ($externalId === '') {
                continue;
            }

            EmmDevice::updateOrCreate(
                ['provider' => $this->provider->name(), 'external_device_id' => $externalId],
                [
                    'device_name' => $raw['device_name'] ?? $raw['name'] ?? null,
                    'serial_number' => $raw['serial_number'] ?? null,
                    'model' => $raw['model'] ?? $raw['model_name'] ?? null,
                    'os_version' => $raw['os_version'] ?? null,
                    'enrollment_mode' => $raw['enrollment_mode'] ?? 'fully_managed',
                    'status' => strtolower((string) ($raw['status'] ?? 'enrolled')),
                    'last_synced_at' => now(),
                    'raw_metadata' => $raw,
                ]
            );
            $count++;
        }

        AuditLogger::log('emm.devices_synced', null, [
            'provider' => $this->provider->name(),
            'synced_count' => $count,
            'actor_id' => $actor?->id,
        ]);

        return ['ok' => true, 'synced' => $count, 'message' => "Synced {$count} EMM device(s)."];
    }

    /**
     * Detect any requested settings that are unconfirmed/unsupported in the provider API.
     *
     * @return array<int, string>
     */
    public function detectUnsupportedFeatures(array $settings): array
    {
        $unsupported = [];
        $caps = $this->provider->supportedCapabilities();
        $perms = $settings['permissions'] ?? [];

        if (! ($caps['per_app_permissions']['supported'] ?? false)) {
            foreach (['camera_policy', 'mic_policy', 'location_policy'] as $key) {
                if (! empty($perms[$key]) && $perms[$key] !== 'user_controlled') {
                    $unsupported[] = "per_app_permissions:{$key}";
                }
            }
        }

        return $unsupported;
    }

    public function publishAndAssignToDevice(
        EmmPolicy $policy,
        EmmPolicyVersion $version,
        EmmDevice $emmDevice,
        ?User $actor = null
    ): EmmPolicyAssignment {
        $unsupported = $this->detectUnsupportedFeatures($version->settings ?? []);

        $assignment = EmmPolicyAssignment::create([
            'emm_policy_id' => $policy->id,
            'emm_policy_version_id' => $version->id,
            'target_type' => 'device',
            'emm_device_id' => $emmDevice->id,
            'compliance_status' => 'pending',
            'last_synced_at' => now(),
        ]);

        if (! config('emm.enabled', false)) {
            $assignment->update([
                'compliance_status' => 'failed',
                'error_reason' => 'EMM integration is disabled (EMM_ENABLED=false).',
                'last_synced_at' => now(),
            ]);

            return $assignment;
        }

        $profileId = $policy->external_profile_id;
        if (! $profileId) {
            $created = $this->provider->createProfile($policy->name, $policy->description);
            if (! $created['ok']) {
                $assignment->update([
                    'compliance_status' => 'failed',
                    'error_reason' => $created['message'] ?? 'Failed to create provider profile.',
                    'last_synced_at' => now(),
                ]);

                return $assignment;
            }
            $profileId = $created['profile_id'];
            $policy->update(['external_profile_id' => $profileId]);
        }

        $settings = $version->settings ?? [];

        if (! empty($settings['passcode'])) {
            $res = $this->provider->addPasscodePayload($profileId, $settings['passcode']);
            if (! $res['ok']) {
                return $this->failAssignment($assignment, 'Passcode payload failed: ' . ($res['message'] ?? 'error'));
            }
        }

        if (! empty($settings['restrictions'])) {
            $res = $this->provider->addRestrictionsPayload($profileId, $settings['restrictions']);
            if (! $res['ok']) {
                return $this->failAssignment($assignment, 'Restrictions payload failed: ' . ($res['message'] ?? 'error'));
            }
        }

        if (($settings['kiosk']['mode'] ?? 'none') !== 'none') {
            $res = $this->provider->addKioskPayload($profileId, $settings['kiosk']);
            if (! $res['ok']) {
                return $this->failAssignment($assignment, 'Kiosk payload failed: ' . ($res['message'] ?? 'error'));
            }
        }

        $pub = $this->provider->publishProfile($profileId);
        if (! $pub['ok']) {
            return $this->failAssignment($assignment, 'Publish failed: ' . ($pub['message'] ?? 'error'));
        }

        $assignRes = $this->provider->assignProfileToDevice($emmDevice->external_device_id, $profileId);
        if (! $assignRes['ok']) {
            return $this->failAssignment($assignment, 'Assign failed: ' . ($assignRes['message'] ?? 'error'));
        }

        $policy->update(['is_published' => true]);
        $version->update(['published_at' => now()]);

        $finalStatus = $unsupported !== [] ? 'unsupported' : 'applied';
        $errorReason = $unsupported !== []
            ? 'Core payloads applied; unconfirmed features skipped: ' . implode(', ', $unsupported)
            : null;

        $assignment->update([
            'compliance_status' => $finalStatus,
            'error_reason' => $errorReason,
            'last_synced_at' => now(),
        ]);

        AuditLogger::log('emm.policy_assigned', $emmDevice, [
            'policy_id' => $policy->id,
            'policy_name' => $policy->name,
            'version' => $version->version,
            'compliance_status' => $finalStatus,
            'unsupported' => $unsupported,
            'actor_id' => $actor?->id,
        ]);

        return $assignment;
    }

    public function publishAndAssignToGroup(
        EmmPolicy $policy,
        EmmPolicyVersion $version,
        string $externalGroupId,
        ?string $groupName = null,
        ?User $actor = null
    ): EmmPolicyAssignment {
        $unsupported = $this->detectUnsupportedFeatures($version->settings ?? []);

        $assignment = EmmPolicyAssignment::create([
            'emm_policy_id' => $policy->id,
            'emm_policy_version_id' => $version->id,
            'target_type' => 'group',
            'external_group_id' => $externalGroupId,
            'group_name' => $groupName ?: $externalGroupId,
            'compliance_status' => 'pending',
            'last_synced_at' => now(),
        ]);

        if (! config('emm.enabled', false)) {
            return $this->failAssignment($assignment, 'EMM integration is disabled (EMM_ENABLED=false).');
        }

        $profileId = $this->ensurePublishedProfile($policy, $version, $assignment);
        if (! $profileId) {
            return $assignment->fresh();
        }

        $assignRes = $this->provider->assignProfileToGroup($externalGroupId, $profileId);
        if (! $assignRes['ok']) {
            return $this->failAssignment($assignment, 'Group assign failed: ' . ($assignRes['message'] ?? 'error'));
        }

        $finalStatus = $unsupported !== [] ? 'unsupported' : 'applied';
        $errorReason = $unsupported !== []
            ? 'Core payloads applied; unconfirmed features skipped: ' . implode(', ', $unsupported)
            : null;

        $assignment->update([
            'compliance_status' => $finalStatus,
            'error_reason' => $errorReason,
            'last_synced_at' => now(),
        ]);

        AuditLogger::log('emm.policy_assigned_group', $policy, [
            'policy_id' => $policy->id,
            'version' => $version->version,
            'external_group_id' => $externalGroupId,
            'compliance_status' => $finalStatus,
            'actor_id' => $actor?->id,
        ]);

        return $assignment;
    }

    public function syncDeviceCompliance(EmmDevice $emmDevice, ?User $actor = null): array
    {
        if (! config('emm.enabled', false)) {
            return ['ok' => false, 'message' => 'EMM integration is disabled (EMM_ENABLED=false).'];
        }

        $res = $this->provider->getDeviceProfiles($emmDevice->external_device_id);
        if (! $res['ok']) {
            return ['ok' => false, 'message' => $res['message'] ?? 'Failed to fetch device profiles.'];
        }

        $byProfileId = [];
        foreach ($res['profiles'] as $p) {
            $pid = (string) ($p['profile_id'] ?? $p['id'] ?? '');
            if ($pid !== '') {
                $byProfileId[$pid] = strtolower((string) ($p['status'] ?? 'applied'));
            }
        }

        $updated = 0;
        $emmDevice->assignments()->with('policy')->get()->each(function (EmmPolicyAssignment $assignment) use ($byProfileId, &$updated) {
            $pid = (string) ($assignment->policy?->external_profile_id ?? '');
            if ($pid !== '' && isset($byProfileId[$pid])) {
                $status = match ($byProfileId[$pid]) {
                    'succeeded', 'applied', 'executed' => $assignment->compliance_status === 'unsupported' ? 'unsupported' : 'applied',
                    'failed', 'error' => 'failed',
                    default => 'pending',
                };
                $assignment->update([
                    'compliance_status' => $status,
                    'last_synced_at' => now(),
                ]);
                $updated++;
            }
        });

        $emmDevice->update(['last_synced_at' => now()]);

        AuditLogger::log('emm.compliance_synced', $emmDevice, [
            'updated_assignments' => $updated,
            'actor_id' => $actor?->id,
        ]);

        return ['ok' => true, 'message' => "Synced compliance for {$updated} assignment(s)."];
    }

    protected function ensurePublishedProfile(EmmPolicy $policy, EmmPolicyVersion $version, EmmPolicyAssignment $assignment): ?string
    {
        $profileId = $policy->external_profile_id;
        if (! $profileId) {
            $created = $this->provider->createProfile($policy->name, $policy->description);
            if (! $created['ok']) {
                $this->failAssignment($assignment, $created['message'] ?? 'Failed to create provider profile.');

                return null;
            }
            $profileId = $created['profile_id'];
            $policy->update(['external_profile_id' => $profileId]);
        }

        $settings = $version->settings ?? [];
        if (! empty($settings['passcode'])) {
            $res = $this->provider->addPasscodePayload($profileId, $settings['passcode']);
            if (! $res['ok']) {
                $this->failAssignment($assignment, 'Passcode payload failed: ' . ($res['message'] ?? 'error'));

                return null;
            }
        }
        if (! empty($settings['restrictions'])) {
            $res = $this->provider->addRestrictionsPayload($profileId, $settings['restrictions']);
            if (! $res['ok']) {
                $this->failAssignment($assignment, 'Restrictions payload failed: ' . ($res['message'] ?? 'error'));

                return null;
            }
        }
        if (($settings['kiosk']['mode'] ?? 'none') !== 'none') {
            $res = $this->provider->addKioskPayload($profileId, $settings['kiosk']);
            if (! $res['ok']) {
                $this->failAssignment($assignment, 'Kiosk payload failed: ' . ($res['message'] ?? 'error'));

                return null;
            }
        }

        $pub = $this->provider->publishProfile($profileId);
        if (! $pub['ok']) {
            $this->failAssignment($assignment, 'Publish failed: ' . ($pub['message'] ?? 'error'));

            return null;
        }

        $policy->update(['is_published' => true]);
        $version->update(['published_at' => now()]);

        return $profileId;
    }

    public function issueDeviceCommand(
        EmmDevice $emmDevice,
        string $commandType,
        array $payload,
        User $actor
    ): EmmCommand {
        if ($commandType === 'wipe') {
            if (! config('emm.wipe_enabled', false)) {
                return $this->recordCommand($emmDevice, $commandType, $payload, 'unsupported', 'EMM remote wipe is disabled (EMM_WIPE_ENABLED=false).', $actor);
            }
            if (! $actor->isSuperAdmin()) {
                return $this->recordCommand($emmDevice, $commandType, $payload, 'failed', 'Only super administrators can issue an EMM wipe.', $actor);
            }
        }

        if (! config('emm.enabled', false)) {
            return $this->recordCommand($emmDevice, $commandType, $payload, 'failed', 'EMM integration is disabled (EMM_ENABLED=false).', $actor);
        }

        if (in_array(strtolower((string) $emmDevice->status), ['offline', 'removed'], true)) {
            return $this->recordCommand($emmDevice, $commandType, $payload, 'failed', "EMM device is {$emmDevice->status}.", $actor);
        }

        $hasDuplicate = EmmCommand::where('emm_device_id', $emmDevice->id)
            ->where('command_type', $commandType)
            ->whereIn('status', ['pending', 'sent'])
            ->exists();

        if ($hasDuplicate) {
            return $this->recordCommand($emmDevice, $commandType, $payload, 'failed', "A '{$commandType}' command is already pending or in-flight for this device.", $actor);
        }

        $result = DB::transaction(function () use ($emmDevice, $commandType, $payload) {
            return match ($commandType) {
                'lock' => $this->provider->lockDevice($emmDevice->external_device_id),
                'wipe' => $this->provider->wipeDevice($emmDevice->external_device_id, (string) config('emm.manageengine.wipe_action', 'complete_wipe')),
                'install_app' => $this->provider->installApps($emmDevice->external_device_id, $payload['app_ids'] ?? []),
                'uninstall_app' => $this->provider->uninstallApps($emmDevice->external_device_id, $payload['app_ids'] ?? []),
                'block_app' => $this->provider->blocklistAppsOnDevice($emmDevice->external_device_id, $payload['app_group_ids'] ?? []),
                'unblock_app' => $this->provider->unblockAppsOnDevice($emmDevice->external_device_id, $payload['app_group_ids'] ?? []),
                'remove_policy' => $this->provider->removeProfileFromDevice($emmDevice->external_device_id, (string) ($payload['profile_id'] ?? '')),
                default => ['ok' => false, 'message' => "Unsupported EMM command: {$commandType}"],
            };
        });

        $status = $result['ok'] ? 'applied' : 'failed';
        $cmd = $this->recordCommand(
            $emmDevice,
            $commandType,
            $payload,
            $status,
            $result['ok'] ? null : ($result['message'] ?? 'Provider error'),
            $actor
        );

        AuditLogger::log("emm.command_{$commandType}", $emmDevice, [
            'command_id' => $cmd->id,
            'status' => $status,
            'error_reason' => $cmd->error_reason,
            'actor_id' => $actor->id,
        ]);

        return $cmd;
    }

    protected function failAssignment(EmmPolicyAssignment $assignment, string $reason): EmmPolicyAssignment
    {
        $assignment->update([
            'compliance_status' => 'failed',
            'error_reason' => $reason,
            'last_synced_at' => now(),
        ]);

        return $assignment;
    }

    protected function recordCommand(
        EmmDevice $emmDevice,
        string $commandType,
        array $payload,
        string $status,
        ?string $errorReason,
        User $actor
    ): EmmCommand {
        return EmmCommand::create([
            'emm_device_id' => $emmDevice->id,
            'command_type' => $commandType,
            'payload' => $payload,
            'status' => $status,
            'error_reason' => $errorReason,
            'retry_count' => 0,
            'issued_by' => $actor->id,
            'executed_at' => $status === 'applied' ? now() : null,
        ]);
    }
}
