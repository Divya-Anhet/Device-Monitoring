<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\DeviceEnrollmentRequest;
use App\Http\Requests\Api\StoreDeviceActivitiesRequest;
use App\Http\Requests\Api\SyncApplicationsRequest;
use App\Http\Requests\Api\UpdateCommandResultRequest;
use App\Models\Device;
use App\Models\DeviceActivity;
use App\Models\DeviceCommand;
use App\Models\DeviceInstalledApplication;
use App\Models\DeviceStatusLog;
use App\Services\AuditLogger;
use Carbon\Carbon;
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

        $device = Device::where('enrollment_token_hash', $tokenHash)->first();

        if (! $device || ! $device->isPending()) {
            return response()->json([
                'message' => 'Invalid or expired device enrollment credentials.',
            ], Response::HTTP_UNAUTHORIZED);
        }

        if ($device->enrollment_token_expires_at && $device->enrollment_token_expires_at->isPast()) {
            return response()->json([
                'message' => 'Enrollment token has expired. Please contact your system administrator to generate a new enrollment token.',
            ], Response::HTTP_UNAUTHORIZED);
        }

        if ($device->platform !== $request->platform) {
            return response()->json([
                'message' => "Platform mismatch. This enrollment token is provisioned specifically for {$device->platform} devices.",
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        // Prevent duplicate hardware registration across other enrolled devices
        $hardwareConflict = Device::where('hardware_uuid', $request->hardware_uuid)
            ->where('id', '!=', $device->id)
            ->where('status', 'enrolled')
            ->exists();

        if ($hardwareConflict) {
            return response()->json([
                'message' => 'Duplicate device rejected. This hardware identifier is already enrolled under another device record.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        // Generate permanent API authentication Bearer token for client agent
        $plainApiToken = 'dvt_' . Str::random(48);

        $device->update([
            'hardware_uuid' => $request->hardware_uuid,
            'name' => $request->filled('device_name') ? $request->device_name : $device->name,
            'os_name' => $request->os_name,
            'os_version' => $request->os_version,
            'serial_number' => $request->serial_number ?: $device->serial_number,
            'status' => 'enrolled',
            'enrollment_token_hash' => null, // Consume one-time enrollment token
            'enrollment_token_expires_at' => null,
            'api_token_hash' => hash('sha256', $plainApiToken),
            'ip_address' => $request->ip(),
            'enrolled_at' => now(),
            'last_seen_at' => now(),
        ]);

        DeviceStatusLog::create([
            'device_id' => $device->id,
            'status' => 'online',
            'changed_at' => now(),
        ]);

        AuditLogger::log('device_enrolled', $device, [
            'platform' => $device->platform,
            'hardware_uuid' => $device->hardware_uuid,
        ]);

        return response()->json([
            'message' => 'Device successfully enrolled.',
            'device_uid' => $device->device_uid,
            'name' => $device->name,
            'platform' => $device->platform,
            'status' => 'enrolled',
            'device_token' => $plainApiToken, // Returned ONLY ONCE in enrollment handshake
            'enrolled_at' => $device->enrolled_at->toIso8601String(),
        ], Response::HTTP_OK);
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
            'last_seen_at' => $device->last_seen_at ? $device->last_seen_at->toIso8601String() : null,
        ]);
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

        $wasOffline = ! $device->isOnline();

        $telemetryData['last_seen_at'] = now();
        $telemetryData['ip_address'] = $request->ip();

        $device->update($telemetryData);

        // Check if device transitioned to online from offline
        if ($wasOffline) {
            $lastLog = DeviceStatusLog::where('device_id', $device->id)->latest('changed_at')->first();
            if (! $lastLog || $lastLog->status !== 'online') {
                DeviceStatusLog::create([
                    'device_id' => $device->id,
                    'status' => 'online',
                    'changed_at' => now(),
                ]);
            }
        }

        // Atomic retrieval & status update of pending commands to prevent double delivery
        $pendingCommands = DB::transaction(function () use ($device) {
            $commands = DeviceCommand::where('device_id', $device->id)
                ->where('status', 'pending')
                ->lockForUpdate()
                ->get();

            if ($commands->isNotEmpty()) {
                $now = now();
                DeviceCommand::whereIn('id', $commands->pluck('id'))->update([
                    'status' => 'sent',
                    'sent_at' => $now,
                ]);
            }

            return $commands->map(fn (DeviceCommand $cmd) => [
                'id' => $cmd->id,
                'type' => $cmd->type,
            ])->values()->all();
        });

        return response()->json([
            'status' => 'acknowledged',
            'device_uid' => $device->device_uid,
            'timestamp' => now()->toIso8601String(),
            'server_time' => now()->toIso8601String(),
            'heartbeat_interval' => (int) config('monitoring.heartbeat_interval', 10),
            'pending_commands' => $pendingCommands,
        ]);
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

                $startedAt = Carbon::parse($item['started_at']);
                $endedAt = ! empty($item['ended_at']) ? Carbon::parse($item['ended_at']) : null;
                $duration = $item['duration_seconds'] ?? null;

                if ($endedAt && is_null($duration)) {
                    $duration = max(0, $endedAt->diffInSeconds($startedAt));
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

        $device->installedApplications()->delete();

        $appsData = collect($request->applications)->map(function ($app) use ($device) {
            return [
                'device_id' => $device->id,
                'name' => $app['name'],
                'version' => $app['version'] ?? null,
                'publisher' => $app['publisher'] ?? null,
                'installed_at' => ! empty($app['installed_at']) ? Carbon::parse($app['installed_at'])->format('Y-m-d') : null,
                'size' => $app['size'] ?? null,
                'created_at' => now(),
                'updated_at' => now(),
            ];
        })->all();

        DeviceInstalledApplication::insert($appsData);

        return response()->json([
            'message' => 'Applications successfully synchronized.',
            'device_uid' => $device->device_uid,
            'total_installed' => count($appsData),
        ], Response::HTTP_OK);
    }
}
