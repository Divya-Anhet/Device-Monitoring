<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\DeviceEnrollmentRequest;
use App\Http\Requests\Api\SyncApplicationsRequest;
use App\Models\Device;
use App\Models\DeviceInstalledApplication;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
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
        ]), fn ($val) => ! is_null($val));

        $telemetryData['last_seen_at'] = now();
        $telemetryData['ip_address'] = $request->ip();

        $device->update($telemetryData);

        return response()->json([
            'status' => 'acknowledged',
            'device_uid' => $device->device_uid,
            'timestamp' => now()->toIso8601String(),
        ]);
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
