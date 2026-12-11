<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\ScreenSession;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

class DeviceScreenSessionController extends Controller
{
    /**
     * Record the employee's Allow or Deny consent decision.
     */
    public function respond(Request $request, ScreenSession $session): JsonResponse
    {
        /** @var Device $device */
        $device = $request->get('device');

        if ($session->device_id !== $device->id) {
            return response()->json([
                'message' => 'Forbidden. This screen session does not belong to the authenticated device.',
            ], Response::HTTP_FORBIDDEN);
        }

        $validated = $request->validate([
            'allow' => ['required', 'boolean'],
            'consent_mode' => ['sometimes', 'in:interactive,standing,admin_bypass'],
        ]);

        if ($session->status !== 'requested') {
            return response()->json([
                'message' => 'Screen session is no longer awaiting a response.',
                'status' => $session->status,
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $session->loadMissing('requester');
        $allow = (bool) $validated['allow'];

        if ($allow && $device->admin_locked) {
            $session->closeSession('ended', 'lock_active');

            AuditLogger::log('screen.end', $session, [
                'device_id' => $device->id,
                'device_uid' => $device->device_uid,
                'reason' => 'lock_active',
                'admin_name' => $session->requester?->name,
            ]);

            return response()->json([
                'message' => 'Cannot start screen viewing while device is locked by administrator.',
                'status' => $session->status,
                'end_reason' => $session->end_reason,
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $now = now();

        if ($allow) {
            $session->update([
                'status' => 'active',
                'responded_at' => $now,
                'started_at' => $now,
            ]);

            AuditLogger::log('screen.allow', $session, [
                'consent_mode' => $validated['consent_mode'] ?? 'interactive',
                'device_id' => $device->id,
                'device_uid' => $device->device_uid,
                'admin_name' => $session->requester?->name,
            ]);
        } else {
            $session->update([
                'status' => 'denied',
                'responded_at' => $now,
                'ended_at' => $now,
            ]);
            $session->deleteFrameFile();

            AuditLogger::log('screen.deny', $session, [
                'device_id' => $device->id,
                'device_uid' => $device->device_uid,
                'admin_name' => $session->requester?->name,
            ]);
        }

        return response()->json([
            'id' => $session->id,
            'status' => $session->status,
        ], Response::HTTP_OK);
    }

    /**
     * Receive and overwrite the latest JPEG screenshot frame for an active session.
     */
    public function frame(Request $request, ScreenSession $session): JsonResponse
    {
        /** @var Device $device */
        $device = $request->get('device');

        if ($session->device_id !== $device->id) {
            return response()->json([
                'message' => 'Forbidden. This screen session does not belong to the authenticated device.',
            ], Response::HTTP_FORBIDDEN);
        }

        if ($session->status !== 'active') {
            return response()->json([
                'message' => 'Screen session is not active.',
                'continue' => false,
                'status' => $session->status,
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($device->admin_locked) {
            $session->closeSession('ended', 'lock_active');

            return response()->json([
                'continue' => false,
                'status' => 'ended',
                'end_reason' => 'lock_active',
            ], Response::HTTP_OK);
        }

        if ($session->secondsRemaining() === 0) {
            $session->closeSession('ended', 'max_duration');

            return response()->json([
                'continue' => false,
                'status' => 'ended',
                'end_reason' => 'max_duration',
            ], Response::HTTP_OK);
        }

        $contentType = strtolower((string) $request->header('Content-Type', ''));
        if (! str_contains($contentType, 'image/jpeg')) {
            return response()->json([
                'message' => 'Content-Type must be image/jpeg.',
                'continue' => true,
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $rawBytes = $request->getContent();
        $maxBytes = (int) config('monitoring.screen_view.frame_max_bytes', 1500000);
        $byteLength = strlen($rawBytes);

        if ($byteLength === 0 || $byteLength > $maxBytes) {
            return response()->json([
                'message' => "Frame payload must be between 1 and {$maxBytes} bytes.",
                'continue' => true,
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        // Verify JPEG magic bytes (FF D8 FF)
        if ($byteLength < 3 || substr($rawBytes, 0, 3) !== "\xFF\xD8\xFF") {
            return response()->json([
                'message' => 'Invalid JPEG payload (magic bytes mismatch).',
                'continue' => true,
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        Storage::disk('local')->put($session->frameStoragePath(), $rawBytes);

        $now = now();

        $session->update([
            'last_frame_at' => $now,
            'frame_count' => $session->frame_count + 1,
        ]);

        // Treat a valid frame upload as device liveness so active streams stay online
        $device->update([
            'last_seen_at' => $now,
        ]);

        return response()->json([
            'continue' => true,
            'frame_count' => $session->frame_count,
        ], Response::HTTP_OK);
    }

    /**
     * End an open screen session from the agent side (e.g. employee_stopped or agent_stopped).
     */
    public function end(Request $request, ScreenSession $session): JsonResponse
    {
        /** @var Device $device */
        $device = $request->get('device');

        if ($session->device_id !== $device->id) {
            return response()->json([
                'message' => 'Forbidden. This screen session does not belong to the authenticated device.',
            ], Response::HTTP_FORBIDDEN);
        }

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:100'],
        ]);

        $reason = $validated['reason'] ?? 'employee_stopped';

        if ($session->isOpen()) {
            $session->loadMissing('requester');
            $session->closeSession('ended', $reason);

            AuditLogger::log('screen.end', $session, [
                'device_id' => $device->id,
                'device_uid' => $device->device_uid,
                'reason' => $reason,
                'admin_name' => $session->requester?->name,
            ]);
        }

        return response()->json([
            'id' => $session->id,
            'status' => $session->status,
            'end_reason' => $session->end_reason,
        ], Response::HTTP_OK);
    }
}
