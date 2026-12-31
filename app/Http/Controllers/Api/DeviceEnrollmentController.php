<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\DeviceEnrollmentRequest;
use App\Http\Requests\Api\StoreDeviceActivitiesRequest;
use App\Http\Requests\Api\SyncApplicationsRequest;
use App\Http\Requests\Api\UpdateCommandResultRequest;
use App\Models\AndroidManagementEnrollment;
use App\Models\Device;
use App\Models\DeviceActivity;
use App\Models\DeviceCommand;
use App\Models\DeviceConsent;
use App\Models\DeviceInstalledApplication;
use App\Models\DeviceLocation;
use App\Models\DevicePolicyStatus;
use App\Models\DeviceStatusLog;
use App\Models\DeviceSupportConsent;
use App\Models\PolicyProfile;
use App\Models\ScreenSession;
use App\Models\SecurityAlert;
use App\Services\AndroidAppJobs;
use App\Services\AndroidPolicySync;
use App\Services\AuditLogger;
use App\Services\OfflineUnlockService;
use App\Services\RemoteSupport;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class DeviceEnrollmentController extends Controller
{
    /**
     * Handshake and enroll a client monitoring agent (Windows / Android).
     */
    public function enroll(DeviceEnrollmentRequest $request): JsonResponse
    {
        $tokenHash = hash('sha256', $request->enrollment_token);

        $managed = str_starts_with($request->enrollment_token, 'DPC-');
        if ($managed) {
            abort_unless(config('android_management.enabled'), 404);
            abort_unless($request->isSecure(), 403);
            abort_unless(preg_match('/^DPC-[A-Za-z0-9]{48}$/D', $request->enrollment_token), 401);
            abort_unless($request->platform === 'android' && $request->filled('android_management.enrollment_id')
                && $request->boolean('android_management.device_owner')
                && $request->boolean('android_management.device_admin_active')
                && $request->boolean('accepted_consent') && $request->filled('support_consent_version'),
                422, 'Fully Managed enrollment requires an active Device Owner and consent.');
            $device = AndroidManagementEnrollment::with('device')->where('ticket_hash', $tokenHash)->first()?->device;
        } else {
            $device = Device::where('enrollment_token_hash', $tokenHash)->first();
        }

        if (! $device || ($managed ? $device->isRevoked() : ! $device->isPending())) {
            return response()->json([
                'message' => 'Invalid or expired device enrollment credentials.',
            ], Response::HTTP_UNAUTHORIZED);
        }

        if (! $managed && $device->enrollment_token_expires_at && $device->enrollment_token_expires_at->isPast()) {
            return response()->json([
                'message' => 'Enrollment token has expired. Please contact your system administrator to generate a new enrollment token.',
            ], Response::HTTP_UNAUTHORIZED);
        }

        if ($device->platform !== $request->platform) {
            return response()->json([
                'message' => "Platform mismatch. This enrollment token is provisioned specifically for {$device->platform} devices.",
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $outcome = DB::transaction(function () use ($request, $device, $managed, $tokenHash) {
                $lockedDevice = Device::whereKey($device->id)->lockForUpdate()->first();

                if (! $lockedDevice || $lockedDevice->isRevoked()) {
                    return ['status' => 'unauthorized'];
                }

                $management = AndroidManagementEnrollment::find($lockedDevice->id);
                $identityHash = null;
                if ($managed) {
                    if (! $management?->acceptsTicket($tokenHash)) {
                        return ['status' => 'unauthorized'];
                    }
                    $identityHash = hash('sha256', $management->organization_id.':'.$request->input('android_management.enrollment_id'));
                    if ($management->identity_hash && ! hash_equals($management->identity_hash, $identityHash)) {
                        return ['status' => 'managed_identity_conflict'];
                    }
                } elseif (! $lockedDevice->isPending() || ! hash_equals((string) $lockedDevice->enrollment_token_hash, $tokenHash)
                    || $lockedDevice->enrollment_token_expires_at?->isPast() || ($management && ! $management->isStandardMonitoring())) {
                    return ['status' => 'unauthorized'];
                }

                // A previously bound managed device uses its enrollment-specific ID across a reset.
                if ((! $managed || ! $management->identity_hash)
                    && $lockedDevice->hardware_uuid && $lockedDevice->hardware_uuid !== $request->hardware_uuid) {
                    return [
                        'status' => 'hardware_mismatch',
                        'device' => $lockedDevice,
                    ];
                }

                // Check inside the transaction if another record holds the same hardware_uuid
                $existingDevice = Device::where('hardware_uuid', $request->hardware_uuid)
                    ->where('id', '!=', $lockedDevice->id)
                    ->lockForUpdate()
                    ->first();

                if ($existingDevice) {
                    if ($managed) {
                        return ['status' => 'managed_identity_conflict'];
                    }
                    if ($existingDevice->isRevoked()) {
                        // Release the UUID from the revoked row while keeping the row and its history
                        $existingDevice->update(['hardware_uuid' => null]);
                    } else {
                        return [
                            'status' => 'conflict',
                            'conflicting_device' => $existingDevice,
                        ];
                    }
                }

                // Generate permanent API authentication Bearer token and per-device offline unlock secret
                // Production upgrade note: use Android Enterprise DPC + Ed25519 keys instead of symmetric HMAC secrets
                $plainApiToken = 'dvt_' . Str::random(48);
                $deviceSecret = OfflineUnlockService::generateSecret();

                $lockedDevice->update([
                    'hardware_uuid' => $request->hardware_uuid,
                    'name' => $request->filled('device_name') ? $request->device_name : $lockedDevice->name,
                    'os_name' => $request->os_name,
                    'os_version' => $request->os_version,
                    'serial_number' => $request->serial_number ?: $lockedDevice->serial_number,
                    'status' => 'enrolled',
                    'enrollment_token_hash' => null, // Consume one-time enrollment token
                    'enrollment_token_expires_at' => null,
                    'api_token_hash' => hash('sha256', $plainApiToken),
                    'capabilities' => null,
                    'device_secret' => $deviceSecret,
                    'offline_grace_seconds' => $lockedDevice->offline_grace_seconds ?: 120,
                    'ip_address' => $request->ip(),
                    'enrolled_at' => now(),
                    'last_seen_at' => now(),
                    'uninstalled_at' => null,
                    'uninstall_acknowledged_at' => null,
                ]);

                if ($managed) {
                    $management->update([
                        'identity_hash' => $identityHash,
                        'state' => 'awaiting_check_in',
                        'ticket_hash' => null,
                        'ticket_expires_at' => null,
                        'ticket_issued_by' => null,
                        'capabilities' => null,
                        'reported_at' => null,
                    ]);
                    // Credentials and connection attempts from the previous registration are stale.
                    $lockedDevice->update(['browser_token_hash' => null]);
                    $lockedDevice->commands()->whereIn('status', ['pending', 'sent'])->update([
                        'status' => 'failed', 'result_message' => 'management_reenrolled', 'completed_at' => now(),
                    ]);
                    AuditLogger::log('android_management.enrolled', $lockedDevice, ['organization_id' => $management->organization_id]);
                }

                SecurityAlert::resolveIncidents($lockedDevice, ['agent_uninstalled', 'unexpected_offline', 'prolonged_offline']);
                $consent = null;
                if ($lockedDevice->platform === 'android' && $lockedDevice->employee_id && $request->filled('support_consent_version')) {
                    $consent = DeviceSupportConsent::acceptFor($lockedDevice);
                }

                if ($request->boolean('accepted_consent')) {
                    $consentVersion = max(1, (int) ($request->input('consent_version') ?: config('monitoring.consent_version', 1)));
                    $types = $request->input('consent_types');
                    $validTypes = is_array($types) && count($types) > 0
                        ? array_intersect($types, array_keys(DeviceConsent::TYPES))
                        : array_keys(DeviceConsent::TYPES);

                    foreach ($validTypes as $cType) {
                        DeviceConsent::create([
                            'device_id' => $lockedDevice->id,
                            'employee_id' => $lockedDevice->employee_id,
                            'consent_type' => $cType,
                            'version' => $consentVersion,
                            'accepted_at' => now(),
                            'ip' => $request->ip(),
                        ]);
                    }
                }

                DeviceStatusLog::create([
                    'device_id' => $lockedDevice->id,
                    'status' => 'online',
                    'changed_at' => now(),
                ]);

                AuditLogger::log('device_enrolled', $lockedDevice, [
                    'platform' => $lockedDevice->platform,
                    'hardware_uuid' => $lockedDevice->hardware_uuid,
                ]);

                return [
                    'status' => 'enrolled',
                    'device' => $lockedDevice,
                    'plain_api_token' => $plainApiToken,
                    'support_consent_version' => $consent?->version,
                    'device_secret' => $deviceSecret,
                ];
            });
        } catch (QueryException $e) {
            if ($this->isUniqueConstraintViolation($e)) {
                if ($managed) {
                    return response()->json(['message' => 'This management ticket is bound to a different device or the device is already registered.'], 409);
                }

                return $this->duplicateHardwareResponse($device, $request->hardware_uuid);
            }

            throw $e;
        }

        if ($outcome['status'] === 'unauthorized') {
            return response()->json([
                'message' => 'Invalid or expired device enrollment credentials.',
            ], Response::HTTP_UNAUTHORIZED);
        }

        if ($outcome['status'] === 'managed_identity_conflict' || ($managed && $outcome['status'] === 'hardware_mismatch')) {
            AuditLogger::log('android_management.identity_conflict', $device);

            return response()->json(['message' => 'This management ticket is bound to a different device or the device is already registered.'], 409);
        }

        if ($outcome['status'] === 'hardware_mismatch') {
            AuditLogger::log('device_enrollment_conflict', $outcome['device'], [
                'hardware_uuid' => $request->hardware_uuid,
                'reason' => 'reset_hardware_mismatch',
            ]);

            return response()->json([
                'message' => 'Hardware UUID mismatch. This reset enrollment token is bound to a different device.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($outcome['status'] === 'conflict') {
            return $this->duplicateHardwareResponse(
                $device,
                $request->hardware_uuid,
                $outcome['conflicting_device']
            );
        }

        /** @var Device $enrolledDevice */
        $enrolledDevice = $outcome['device'];

        return response()->json([
            'message' => 'Device successfully enrolled.',
            'device_uid' => $enrolledDevice->device_uid,
            'support_consent_version' => $outcome['support_consent_version'],
            'name' => $enrolledDevice->name,
            'platform' => $enrolledDevice->platform,
            'status' => 'enrolled',
            'device_token' => $outcome['plain_api_token'], // Returned ONLY ONCE in enrollment handshake
            'device_secret' => $outcome['device_secret'], // Returned ONLY ONCE for offline HMAC unlock
            'offline_grace_seconds' => (int) ($enrolledDevice->offline_grace_seconds ?? 120),
            'offline_grace_lock_enabled' => (bool) config('monitoring.offline_grace_lock_enabled', false),
            'enrolled_at' => $enrolledDevice->enrolled_at->toIso8601String(),
        ] + ($managed ? ['android_management' => ['state' => 'awaiting_check_in']] : []), Response::HTTP_OK)
            ->header('Cache-Control', 'no-store, private');
    }

    /**
     * Return a 422 response and write an audit log when a hardware UUID is already enrolled.
     */
    protected function duplicateHardwareResponse(Device $attemptingDevice, string $hardwareUuid, ?Device $conflictingDevice = null): JsonResponse
    {
        if ($conflictingDevice && AndroidManagementEnrollment::whereKey($conflictingDevice->id)->exists()) {
            AuditLogger::log('device_enrollment_conflict', $attemptingDevice, ['reason' => 'hardware_already_registered']);

            return response()->json([
                'message' => 'This device is already registered. Contact IT.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        AuditLogger::log('device_enrollment_conflict', $attemptingDevice, array_filter([
            'hardware_uuid' => $hardwareUuid,
            'conflicting_device_uid' => $conflictingDevice?->device_uid,
            'conflicting_status' => $conflictingDevice?->status,
        ], fn ($val) => ! is_null($val)));

        $message = $conflictingDevice && $conflictingDevice->isPending()
            ? "This device is already pending enrollment under [{$conflictingDevice->device_uid}]. Revoke the existing record first."
            : 'This device is already enrolled. Revoke the existing record first.';

        return response()->json(array_filter([
            'message' => $message,
            'conflicting_device_uid' => $conflictingDevice?->device_uid,
            'conflicting_status' => $conflictingDevice?->status,
        ], fn ($val) => ! is_null($val)), Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    /**
     * Determine whether a QueryException represents a unique-constraint violation.
     */
    protected function isUniqueConstraintViolation(QueryException $exception): bool
    {
        if ($exception instanceof UniqueConstraintViolationException) {
            return true;
        }

        $sqlState = (string) ($exception->errorInfo[0] ?? '');
        $driverCode = (int) ($exception->errorInfo[1] ?? 0);

        return $sqlState === '23505'
            || ($sqlState === '23000' && ($driverCode === 1062 || str_contains($exception->getMessage(), 'UNIQUE constraint failed')));
    }

    /**
     * Get current status for an enrolled device agent.
     */
    public function status(Request $request): JsonResponse
    {
        /** @var \App\Models\Device $device */
        $device = $request->get('device');

        return response()->json([
            'device_uid' => $device->device_uid,
            'name' => $device->name,
            'platform' => $device->platform,
            'status' => $device->status,
            'support_consent_version' => $device->platform === 'android' ? DeviceSupportConsent::currentFor($device)?->version : null,
            'last_seen_at' => $device->last_seen_at ? $device->last_seen_at->toIso8601String() : null,
        ]);
    }

    public function acceptSupportConsent(Request $request): JsonResponse
    {
        $request->validate(['version' => ['required', 'integer', 'in:'.DeviceSupportConsent::VERSION]]);
        $authenticated = $request->get('device');

        return DB::transaction(function () use ($authenticated) {
            $device = Device::lockForUpdate()->findOrFail($authenticated->id);
            abort_unless($device->isEnrolled() && $device->api_token_hash === $authenticated->api_token_hash, 401);
            abort_unless($device->platform === 'android' && $device->employee_id, 422, 'An active Android employee assignment is required.');

            $consent = DeviceSupportConsent::acceptFor($device);
            if ($consent->wasRecentlyCreated) {
                AuditLogger::log('device.support_consent', $device, [
                    'employee_id' => $consent->employee_id,
                    'version' => $consent->version,
                ]);
            }

            return response()->json(['support_consent_version' => $consent->version]);
        });
    }

    /**
     * Process heartbeat ping from an enrolled device agent and sync live telemetry.
     */
    public function heartbeat(Request $request): JsonResponse
    {
        /** @var \App\Models\Device $device */
        $device = $request->get('device');

        $telemetryData = array_filter($request->only([
            'model',
            'battery_level',
            'battery_status',
            'ram_total',
            'ram_used',
            'storage_total',
            'storage_used',
            'os_name',
            'os_version',
            'current_username',
        ]), fn ($val) => ! is_null($val));

        if ($request->has('locked_state')) {
            $telemetryData['locked_state'] = (bool) $request->boolean('locked_state');
        }

        $managedState = $this->recordManagementCheckIn($request, $device);
        $wasOffline = $request->attributes->has('device_was_offline')
            ? (bool) $request->attributes->get('device_was_offline')
            : ! $device->isOnline();

        if ($request->has('capabilities') && is_array($request->input('capabilities'))) {
            $request->validate([
                'capabilities' => ['sometimes', 'array'],
                'capabilities.device_owner' => ['sometimes', 'boolean'],
                'capabilities.remote_control' => ['sometimes', 'boolean'],
                'capabilities.screen_capture_blocked' => ['sometimes', 'boolean'],
                'capabilities.screen_view' => ['sometimes', 'boolean'],
                'capabilities.screen_view_requires_consent' => ['sometimes', 'boolean'],
                'capabilities.tamper_protection' => ['sometimes', 'string', 'in:full,limited'],
                'capabilities.consent_valid' => ['sometimes', 'boolean'],
                'capabilities.extension_policy_enforced' => ['sometimes', 'boolean'],
                'capabilities.restart' => ['sometimes', 'boolean'],
                'capabilities.usage_access_granted' => ['sometimes', 'boolean'],
            ]);

            $caps = $request->input('capabilities');
            $telemetryData['capabilities'] = array_merge($device->capabilities ?? [], [
                'device_owner' => array_key_exists('device_owner', $caps) ? (bool) $caps['device_owner'] : ($device->capabilities['device_owner'] ?? false),
                'remote_control' => array_key_exists('remote_control', $caps) ? (bool) $caps['remote_control'] : ($device->capabilities['remote_control'] ?? false),
                'screen_capture_blocked' => (bool) ($caps['screen_capture_blocked'] ?? $device->capabilities['screen_capture_blocked'] ?? false),
                'screen_view' => array_key_exists('screen_view', $caps) ? (bool) $caps['screen_view'] : ($device->capabilities['screen_view'] ?? ($device->platform !== 'android')),
                'screen_view_requires_consent' => array_key_exists('screen_view_requires_consent', $caps) ? (bool) $caps['screen_view_requires_consent'] : ($device->capabilities['screen_view_requires_consent'] ?? true),
                'tamper_protection' => $caps['tamper_protection'] ?? ($device->capabilities['tamper_protection'] ?? 'limited'),
                'consent_valid' => $device->hasValidConsent('remote_control'),
                'extension_policy_enforced' => array_key_exists('extension_policy_enforced', $caps) ? (bool) $caps['extension_policy_enforced'] : ($device->capabilities['extension_policy_enforced'] ?? false),
                'restart' => array_key_exists('restart', $caps) ? (bool) $caps['restart'] : ($device->capabilities['restart'] ?? false),
                'usage_access_granted' => array_key_exists('usage_access_granted', $caps) ? (bool) $caps['usage_access_granted'] : ($device->capabilities['usage_access_granted'] ?? true),
            ]);

            if (($device->capabilities['tamper_protection'] ?? null) === 'full' && ($telemetryData['capabilities']['tamper_protection'] ?? null) === 'limited') {
                SecurityAlert::raiseOnce($device, 'policy_drift', "Tamper protection dropped from full to limited on [{$device->device_uid}].", 'high');
            }
            if ($device->platform === 'windows' && $device->browser_token_hash && ($telemetryData['capabilities']['extension_policy_enforced'] ?? true) === false) {
                SecurityAlert::raiseOnce($device, 'extension_stopped', "Browser extension enterprise policy is not enforced on [{$device->device_uid}].", 'medium');
            }
            if ($device->platform === 'android' && array_key_exists('usage_access_granted', $caps) && $telemetryData['capabilities']['usage_access_granted'] === false) {
                SecurityAlert::raiseOnce($device, 'usage_access_missing', "Usage Access (PACKAGE_USAGE_STATS) is not granted on [{$device->device_uid}].", 'medium');
            }
        }
        if ($device->platform === 'windows' && (RemoteSupport::enabled() || $request->has('capabilities.remote_control'))) {
            $request->validate(['capabilities.remote_control' => ['sometimes', 'boolean']]);
            $telemetryData['capabilities'] = ['remote_control' => $request->boolean('capabilities.remote_control')];
        }
        if ($device->platform === 'windows' && $request->exists('windows_foreground')) {
            $foreground = $request->validate([
                'windows_foreground' => ['nullable', 'array:app_name,window_title,started_at'],
                'windows_foreground.app_name' => ['required_with:windows_foreground', 'string', 'max:255'],
                'windows_foreground.window_title' => ['nullable', 'string', 'max:500'],
                'windows_foreground.started_at' => ['required_with:windows_foreground', 'date_format:Y-m-d\TH:i:sP'],
            ])['windows_foreground'];

            $telemetryData['capabilities'] ??= $device->capabilities ?? [];
            $telemetryData['capabilities']['windows_foreground'] = $foreground && ! $request->boolean('locked_state')
                ? [...$foreground, 'received_at' => now()->toIso8601String()]
                : null;
        }
        $telemetryData['last_seen_at'] = now();
        $telemetryData['ip_address'] = $request->ip();

        DB::transaction(function () use ($device, $telemetryData, $request) {
            $current = Device::whereKey($device->id)->lockForUpdate()->firstOrFail();
            abort_unless($current->api_token_hash === $device->api_token_hash && $current->isEnrolled(), 401);
            $current->update($telemetryData);

            $recovered = ['unexpected_offline', 'prolonged_offline'];
            if ($request->input('capabilities.tamper_protection') === 'full') {
                $recovered[] = 'policy_drift';
                $recovered[] = 'service_tamper';
            }
            if ($request->boolean('capabilities.extension_policy_enforced')) {
                $recovered[] = 'extension_stopped';
            }
            if ($request->boolean('capabilities.usage_access_granted')) {
                $recovered[] = 'usage_access_missing';
            }
            SecurityAlert::resolveIncidents($current, $recovered);
        }, 3);
        $device->refresh();

        // Check if device transitioned to online from offline
        $lastLog = DeviceStatusLog::where('device_id', $device->id)->latest('changed_at')->first();
        if (($wasOffline || $lastLog?->status === 'offline') && (! $lastLog || $lastLog->status !== 'online')) {
            DeviceStatusLog::create([
                'device_id' => $device->id,
                'status' => 'online',
                'changed_at' => now(),
            ]);
        }

        // Atomic retrieval & status update of pending commands to prevent double delivery
        $pendingCommands = DB::transaction(function () use ($device) {
            $now = now();

            // Expire any stale commands (e.g., wipe commands past their TTL) so they never execute
            DeviceCommand::where('device_id', $device->id)
                ->where('status', 'pending')
                ->whereNotNull('expires_at')
                ->where('expires_at', '<=', $now)
                ->update([
                    'status' => 'failed',
                    'result_message' => 'expired',
                    'completed_at' => $now,
                ]);

            $commands = DeviceCommand::where('device_id', $device->id)
                ->where('status', 'pending')
                ->whereNotIn('type', [AndroidPolicySync::COMMAND, AndroidAppJobs::TYPE])
                ->when(! config('monitoring.wipe.enabled', false), fn ($query) => $query->where('type', '!=', 'wipe'))
                ->lockForUpdate()
                ->get();

            if ($commands->isNotEmpty()) {
                DeviceCommand::whereIn('id', $commands->pluck('id'))->update([
                    'status' => 'sent',
                    'sent_at' => $now,
                ]);
            }

            return $commands->map(fn (DeviceCommand $cmd) => [
                'id' => $cmd->id,
                'type' => $cmd->type,
            ] + ($cmd->payload ? ['payload' => $cmd->payload] : []))->values()->all();
        });

        if ($device->platform === 'android' && ($device->capabilities['screen_capture_blocked'] ?? false)) {
            ScreenSession::where('device_id', $device->id)->whereIn('status', ['requested', 'active'])
                ->update(['status' => 'failed', 'end_reason' => 'capture_blocked_by_policy', 'ended_at' => now()]);
        }

        $openScreenSession = ScreenSession::with('requester')
            ->where('device_id', $device->id)
            ->whereIn('status', ['requested', 'active'])
            ->latest('id')
            ->first();

        $approvalScope = null;
        if ($device->platform !== 'android' && $openScreenSession?->requester?->isSuperAdmin() && $device->employee_id && $device->api_token_hash) {
            $assignmentId = $device->assignments()->whereNull('ended_at')->value('id') ?? 0;
            $approvalScope = hash_hmac('sha256', implode(':', [
                $device->id, $device->employee_id, $assignmentId, $openScreenSession->requested_by,
            ]), $device->api_token_hash);
        }

        $screenSessionPayload = $openScreenSession ? [
            'id' => $openScreenSession->id,
            'status' => $openScreenSession->clientStatus(),
            'requires_consent' => (bool) ($openScreenSession->requires_consent ?? true),
            'requested_by_name' => $openScreenSession->requester?->name ?? 'Administrator',
            'approval_scope' => $approvalScope,
            'consent_timeout' => ScreenSession::consentTimeoutFor($device->platform),
            'approval_seconds_remaining' => $openScreenSession->approvalSecondsRemaining($device->platform),
            'frame_interval' => (int) config('monitoring.screen_view.frame_interval', 2),
            'frame_interval_ms' => ScreenSession::frameIntervalMs($device->platform),
            'seconds_remaining' => $openScreenSession->secondsRemaining(),
            'max_duration' => (int) config('monitoring.screen_view.max_duration', 900),
        ] : null;

        $platform = $device->platform ?: 'windows';
        $configuredInterval = (int) config(
            "monitoring.platform.{$platform}.heartbeat_interval",
            config('monitoring.heartbeat_interval', 10)
        );

        $inventoryRefresh = $managedState === 'enrolled' && config('android_management.policies_enabled')
            && config('android_management.enterprise_apps_enabled')
            ? AndroidManagementEnrollment::find($device->id)?->pendingInventoryRefresh()
            : null;

        // Production upgrade note: pair polling heartbeat with WebSockets / push channel for sub-second lock sync
        return response()->json([
            'status' => 'acknowledged',
            'support_consent_version' => $device->platform === 'android' ? DeviceSupportConsent::currentFor($device)?->version : null,
            'consent_version' => (int) config('monitoring.consent_version', 1),
            'consent_valid' => $device->hasValidConsent('remote_control'),
            'device_uid' => $device->device_uid,
            'timestamp' => now()->toIso8601String(),
            'server_time' => now()->toIso8601String(),
            'heartbeat_interval' => $openScreenSession
                ? min($configuredInterval, (int) config('monitoring.screen_view.heartbeat_interval', 3))
                : $configuredInterval,
            'offline_grace_seconds' => (int) ($device->offline_grace_seconds ?? 120),
            'offline_grace_lock_enabled' => (bool) config('monitoring.offline_grace_lock_enabled', false),
            'admin_locked' => (bool) $device->admin_locked,
            'lock_message' => 'This device has been locked by your administrator',
            'screen_session' => $screenSessionPayload,
            'active_remote_session_id' => $device->remoteSessions()->whereIn('status', \App\Models\RemoteSession::OPEN_STATUSES)->value('id'),
            ...(RemoteSupport::enabled() ? ['remote_support' => RemoteSupport::invitation($device)] : []),
            'policy' => PolicyProfile::effectiveForDevice($device),
            ...($managedState !== null ? ['android_management' => [
                'state' => $managedState,
                ...($inventoryRefresh !== null ? ['inventory_refresh_id' => $inventoryRefresh] : []),
                ...(config('android_management.policies_enabled') && $managedState === 'enrolled' ? ['policy_sync' => true, ...(config('android_management.enterprise_apps_enabled') ? ['app_sync' => true] : [])] : []),
            ]] : []),
            'pending_commands' => $pendingCommands,
        ]);
    }

    private function recordManagementCheckIn(Request $request, Device $device): ?string
    {
        if (! config('android_management.enabled') || $device->platform !== 'android' || ! $request->has('android_management')) {
            return null;
        }

        abort_unless($request->isSecure(), 403);
        $data = $request->validate([
            'android_management' => ['required', 'array:protocol,sdk_int,agent_version,device_owner,device_admin_active,usb_data_signaling,sensor_permission_grants,managed_app_policy_v2'],
            'android_management.protocol' => ['required', 'integer', 'in:1'],
            'android_management.sdk_int' => ['required', 'integer', 'between:31,1000'],
            'android_management.agent_version' => ['required', 'string', 'max:40'],
            'android_management.device_owner' => ['required', 'boolean'],
            'android_management.device_admin_active' => ['required', 'boolean'],
            'android_management.usb_data_signaling' => ['required', 'boolean'],
            'android_management.sensor_permission_grants' => ['required', 'boolean'],
            'android_management.managed_app_policy_v2' => ['sometimes', 'boolean'],
            'inventory_refresh_supported' => ['sometimes', 'boolean'],
        ]);
        $capabilities = $data['android_management'];
        if (isset($data['inventory_refresh_supported'])) {
            $capabilities['inventory_refresh'] = (bool) $data['inventory_refresh_supported'];
        }

        return DB::transaction(function () use ($device, $capabilities) {
            $current = Device::lockForUpdate()->findOrFail($device->id);
            abort_unless($current->isEnrolled() && $current->api_token_hash === $device->api_token_hash, 401);

            $management = AndroidManagementEnrollment::find($current->id);
            if (! $management?->identity_hash || ! in_array($management->state, ['awaiting_check_in', 'enrolled', 'owner_lost'], true)) {
                return null;
            }
            $state = $capabilities['device_owner'] && $capabilities['device_admin_active'] ? 'enrolled' : 'owner_lost';
            if ($management->state !== $state) {
                AuditLogger::log('android_management.'.$state, $current, ['organization_id' => $management->organization_id]);
            }
            $management->update(['state' => $state, 'capabilities' => $capabilities, 'reported_at' => now()]);

            return $state;
        });
    }

    /**
     * Record employee acceptance of one-time monitoring consents.
     */
    public function acceptConsents(Request $request): JsonResponse
    {
        /** @var \App\Models\Device $device */
        $device = $request->get('device');

        $validated = $request->validate([
            'consent_types' => ['sometimes', 'array', 'min:1'],
            'consent_types.*' => ['string', 'in:monitoring,screen_view,remote_control'],
            'version' => ['sometimes', 'integer', 'min:1'],
        ]);

        $version = (int) ($validated['version'] ?? config('monitoring.consent_version', 1));
        $types = $validated['consent_types'] ?? array_keys(DeviceConsent::TYPES);

        foreach ($types as $type) {
            DeviceConsent::create([
                'device_id' => $device->id,
                'employee_id' => $device->employee_id,
                'consent_type' => $type,
                'version' => $version,
                'accepted_at' => now(),
                'ip' => $request->ip(),
            ]);
        }

        AuditLogger::log('consent.accepted', $device, [
            'device_id' => $device->id,
            'device_uid' => $device->device_uid,
            'employee_id' => $device->employee_id,
            'consent_types' => $types,
            'version' => $version,
        ]);

        return response()->json([
            'status' => 'accepted',
            'consent_version' => $version,
            'consent_valid' => $device->hasValidConsent('remote_control'),
        ]);
    }

    /**
     * Reconcile an offline HMAC challenge-response unlock performed on the device while disconnected.
     */
    public function offlineUnlockEvent(Request $request): JsonResponse
    {
        /** @var \App\Models\Device $device */
        $device = $request->get('device');

        $validated = $request->validate([
            'unlocked_at' => ['required', 'date'],
            'method' => ['nullable', 'string', 'max:50'],
        ]);

        $unlockedAt = Carbon::parse($validated['unlocked_at']);

        // Conflict rule: if an admin locked the device AFTER the offline unlock timestamp, keep it locked
        if ($device->admin_locked && $device->admin_locked_at && $device->admin_locked_at->greaterThan($unlockedAt)) {
            AuditLogger::log('device.offline_unlock_relock', $device, [
                'device_id' => $device->id,
                'device_uid' => $device->device_uid,
                'unlocked_at' => $unlockedAt->toIso8601String(),
                'admin_locked_at' => $device->admin_locked_at->toIso8601String(),
                'outcome' => 'relock_required',
            ]);

            return response()->json([
                'status' => 'relock_required',
                'should_relock' => true,
                'admin_locked' => true,
                'admin_locked_at' => $device->admin_locked_at->toIso8601String(),
                'lock_message' => 'This device has been locked by your administrator',
            ], Response::HTTP_OK);
        }

        $device->update([
            'admin_locked' => false,
            'admin_locked_at' => null,
            'admin_locked_by' => null,
            'locked_state' => false,
        ]);

        AuditLogger::log('device.offline_unlock', $device, [
            'device_id' => $device->id,
            'device_uid' => $device->device_uid,
            'unlocked_at' => $unlockedAt->toIso8601String(),
            'method' => $validated['method'] ?? 'hmac_challenge',
            'outcome' => 'unlocked',
        ]);

        return response()->json([
            'status' => 'unlocked',
            'should_relock' => false,
            'admin_locked' => false,
        ], Response::HTTP_OK);
    }

    /**
     * Ingest batch of device activity events.
     */
    public function activities(StoreDeviceActivitiesRequest $request): JsonResponse
    {
        /** @var \App\Models\Device $device */
        $device = $request->get('device');
        $activities = $request->validated('activities');

        $accepted = 0;
        $duplicates = 0;

        $latestEventTime = null;
        $latestUsername = null;
        $latestLockState = null;

        // Process in transaction for atomic updates and duplicate protection
        DB::transaction(function () use (
            $device,
            $activities,
            &$accepted,
            &$duplicates,
            &$latestEventTime,
            &$latestUsername,
            &$latestLockState
        ) {
            foreach ($activities as $item) {
                $clientEventId = $item['client_event_id'];

                $exists = DeviceActivity::where('device_id', $device->id)
                    ->where('client_event_id', $clientEventId)
                    ->exists();

                if ($exists) {
                    $duplicates++;
                    continue;
                }

                $appTimezone = config('app.timezone', 'UTC');
                $startedAt = Carbon::parse($item['started_at'])->timezone($appTimezone);
                $endedAt = ! empty($item['ended_at']) ? Carbon::parse($item['ended_at'])->timezone($appTimezone) : null;
                $duration = $item['duration_seconds'] ?? null;

                if ($endedAt && (is_null($duration) || ($device->platform === 'windows' && $item['type'] === 'app_focus'))) {
                    $duration = max(0, (int) $startedAt->diffInSeconds($endedAt));
                }

                // If this is a logout event, close any open login activity for this device
                if ($item['type'] === 'logout') {
                    $openLogin = DeviceActivity::where('device_id', $device->id)
                        ->where('type', 'login')
                        ->whereNull('ended_at')
                        ->latest('started_at')
                        ->first();

                    if ($openLogin) {
                        $logoutTime = $startedAt;
                        $loginDuration = max(0, Carbon::parse($openLogin->started_at)->diffInSeconds($logoutTime));
                        $openLogin->update([
                            'ended_at' => $logoutTime,
                            'duration_seconds' => $loginDuration,
                        ]);
                    }
                }

                DeviceActivity::create([
                    'device_id' => $device->id,
                    'client_event_id' => $clientEventId,
                    'type' => $item['type'],
                    'windows_username' => $item['windows_username'] ?? null,
                    'app_name' => $item['app_name'] ?? null,
                    'process_name' => $item['process_name'] ?? null,
                    'window_title' => $item['window_title'] ?? null,
                    'started_at' => $startedAt,
                    'ended_at' => $endedAt,
                    'duration_seconds' => $duration,
                ]);

                $accepted++;

                // Track latest event for device state update
                if (in_array($item['type'], ['login', 'logout', 'lock', 'unlock'])) {
                    if (is_null($latestEventTime) || $startedAt->greaterThanOrEqualTo($latestEventTime)) {
                        $latestEventTime = $startedAt;

                        if (! empty($item['windows_username'])) {
                            $latestUsername = $item['windows_username'];
                        } elseif ($item['type'] === 'logout') {
                            $latestUsername = null;
                        }

                        if ($item['type'] === 'lock') {
                            $latestLockState = true;
                        } elseif ($item['type'] === 'unlock') {
                            $latestLockState = false;
                        }
                    }
                }
            }

            // Update device latest states if found
            $deviceUpdates = [];
            if (! is_null($latestUsername) || (isset($latestEventTime) && $latestUsername === null)) {
                $deviceUpdates['current_username'] = $latestUsername;
            }
            if (! is_null($latestLockState)) {
                $deviceUpdates['locked_state'] = $latestLockState;
            }
            if (! empty($deviceUpdates)) {
                $device->update($deviceUpdates);
            }
        });

        return response()->json([
            'accepted' => $accepted,
            'duplicates' => $duplicates,
        ], Response::HTTP_OK);
    }

    /**
     * Update command execution result from device agent.
     */
    public function updateCommandResult(
        UpdateCommandResultRequest $request,
        DeviceCommand $command
    ): JsonResponse {
        /** @var \App\Models\Device $device */
        $device = $request->get('device');

        abort_if(in_array($command->type, [AndroidPolicySync::COMMAND, AndroidAppJobs::TYPE], true), 404);

        // Verify command belongs to this device
        if ($command->device_id !== $device->id) {
            return response()->json([
                'message' => 'Forbidden. This command does not belong to the authenticated device.',
            ], Response::HTTP_FORBIDDEN);
        }

        // Only 'sent' commands can be updated
        if ($command->status !== 'sent') {
            return response()->json([
                'message' => 'Unprocessable. Only commands in sent status can be updated.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $status = $request->validated('status');
        $message = $request->validated('message');

        $command->update([
            'status' => $status,
            'result_message' => $message,
            'completed_at' => now(),
        ]);

        if ($command->type === 'lock' && $status === 'success') {
            $device->update([
                'locked_state' => true,
            ]);
        } elseif ($command->type === 'unlock' && $status === 'success') {
            $device->update([
                'locked_state' => false,
            ]);
        }

        AuditLogger::log('command_completed', $command, [
            'device_id' => $device->id,
            'device_uid' => $device->device_uid,
            'command_type' => $command->type,
            'status' => $status,
            'result_message' => $message,
        ]);

        return response()->json([
            'message' => 'Command result recorded.',
            'command_id' => $command->id,
            'status' => $command->status,
        ], Response::HTTP_OK);
    }

    /**
     * Synchronize installed applications inventory reported by device agent.
     */
    public function syncApplications(SyncApplicationsRequest $request): JsonResponse
    {
        /** @var \App\Models\Device $device */
        $device = $request->get('device');

        $applications = $request->validated('applications');
        $refreshId = $request->validated('inventory_refresh_id');
        $total = DB::transaction(function () use ($device, $applications, $refreshId) {
            $currentDevice = Device::lockForUpdate()->findOrFail($device->id);
            abort_unless(
                $currentDevice->isEnrolled() && $currentDevice->api_token_hash === $device->api_token_hash,
                Response::HTTP_UNAUTHORIZED
            );

            $syncedAt = now();
            $appsData = collect($applications)->map(function ($app) use ($device, $syncedAt) {
                return [
                    'device_id' => $device->id,
                    'name' => $app['name'],
                    'package_id' => $app['package_id'] ?? null,
                    'version_code' => $app['version_code'] ?? null,
                    'kiosk_identity' => $device->platform === 'android' && ! empty($app['kiosk_identity'])
                        ? json_encode($app['kiosk_identity'], JSON_THROW_ON_ERROR)
                        : null,
                    'version' => $app['version'] ?? null,
                    'publisher' => $app['publisher'] ?? null,
                    'installed_at' => ! empty($app['installed_at']) ? Carbon::parse($app['installed_at'])->format('Y-m-d') : null,
                    'size' => $app['size'] ?? null,
                    'created_at' => $syncedAt,
                    'updated_at' => $syncedAt,
                ];
            })->all();

            $currentDevice->installedApplications()->delete();
            foreach (array_chunk($appsData, 100) as $batch) {
                DeviceInstalledApplication::insert($batch);
            }
            if ($currentDevice->platform === 'android' && ($enrollment = AndroidManagementEnrollment::find($device->id))) {
                $enrollment->inventory_synced_at = $syncedAt;
                if ($refreshId !== null && $enrollment->pendingInventoryRefresh() === $refreshId && $enrollment->state === 'enrolled') {
                    $enrollment->inventory_refresh_completed_at = $syncedAt;
                }
                $enrollment->save();
            }

            return count($appsData);
        }, 3);

        return response()->json([
            'message' => 'Applications successfully synchronized.',
            'device_uid' => $device->device_uid,
            'total_installed' => $total,
        ], Response::HTTP_OK);
    }

    /**
     * Record an agent uninstall goodbye signal and notify administrators.
     */
    public function uninstall(Request $request): JsonResponse
    {
        /** @var \App\Models\Device $device */
        $device = $request->get('device');

        $attributes = [
            'uninstalled_at' => now(),
            'uninstall_acknowledged_at' => null,
            'api_token_hash' => null,
        ];

        if ($device->platform === 'android') {
            $updated = Device::whereKey($device->id)
                ->where('api_token_hash', $device->api_token_hash)
                ->where('admin_locked', false)
                ->update($attributes + ['browser_token_hash' => null]);
            abort_unless($updated === 1, 409, 'Device is locked or its enrollment changed. Contact IT.');
        } else {
            $device->update($attributes);
        }

        ScreenSession::where('device_id', $device->id)
            ->whereIn('status', ['requested', 'active'])
            ->get()
            ->each(fn (ScreenSession $session) => $session->closeSession('ended', 'agent_stopped'));

        $lastLog = DeviceStatusLog::where('device_id', $device->id)->latest('changed_at')->first();
        if (! $lastLog || $lastLog->status !== 'offline') {
            DeviceStatusLog::create([
                'device_id' => $device->id,
                'status' => 'offline',
                'changed_at' => now(),
            ]);
        }

        AuditLogger::log('device_uninstalled', $device, [
            'device_id' => $device->id,
            'device_uid' => $device->device_uid,
            'name' => $device->name,
            'platform' => $device->platform,
            'employee_id' => $device->employee_id,
        ]);

        SecurityAlert::resolveIncidents($device, ['unexpected_offline', 'prolonged_offline']);
        SecurityAlert::raiseOnce(
            $device,
            'agent_uninstalled',
            "Device [{$device->device_uid}] reported agent uninstall/deactivation.",
            'high',
            ['uninstalled_at' => now()->toIso8601String(), 'platform' => $device->platform]
        );

        return response()->json([
            'message' => 'Agent uninstall recorded.',
            'device_uid' => $device->device_uid,
        ], Response::HTTP_OK);
    }

    public function reportPolicyStatus(Request $request): JsonResponse
    {
        /** @var Device $device */
        $device = $request->get('device');

        $data = $request->validate([
            'policy_profile_id' => ['required', 'integer', 'exists:policy_profiles,id'],
            'version' => ['required', 'integer', 'min:1'],
            'status' => ['required', 'string', 'in:applied,partial,failed'],
            'setting_results' => ['nullable', 'array'],
        ]);

        DevicePolicyStatus::updateOrCreate(
            [
                'device_id' => $device->id,
                'policy_profile_id' => $data['policy_profile_id'],
            ],
            [
                'applied_version' => $data['version'],
                'status' => $data['status'],
                'setting_results' => $data['setting_results'] ?? [],
                'reported_at' => now(),
            ]
        );

        return response()->json(['status' => 'recorded']);
    }

    public function reportLocation(Request $request): JsonResponse
    {
        /** @var Device $device */
        $device = $request->get('device');

        $policy = PolicyProfile::effectiveForDevice($device);
        $enabled = (bool) ($policy['settings']['location_tracking_enabled'] ?? false);
        if (! $enabled) {
            return response()->json(['message' => 'Location tracking is not enabled by policy.'], 403);
        }

        $data = $request->validate([
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'accuracy_meters' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'recorded_at' => ['nullable', 'date'],
        ]);

        DeviceLocation::create([
            'device_id' => $device->id,
            'latitude' => $data['latitude'],
            'longitude' => $data['longitude'],
            'accuracy_meters' => $data['accuracy_meters'] ?? null,
            'recorded_at' => isset($data['recorded_at']) ? Carbon::parse($data['recorded_at']) : now(),
        ]);

        return response()->json(['status' => 'recorded']);
    }
}
