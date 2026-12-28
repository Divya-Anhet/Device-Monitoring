<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\DeviceCommand;
use App\Models\RemoteSession;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class RemoteSessionController extends Controller
{
    /**
     * Start the existing Windows RustDesk command flow.
     */
    public function store(Request $request, Device $device): RedirectResponse|JsonResponse
    {
        if ($device->platform === 'android') {
            return $this->errorResponse($request, 'Open the device’s attended Remote Support page to request Android support.');
        }

        if ($device->platform !== 'windows') {
            return $this->errorResponse($request, 'This RustDesk command is only supported for Windows devices.');
        }

        if (! $device->isEnrolled()) {
            return $this->errorResponse($request, 'Remote control is only available for enrolled devices.');
        }

        if (! $device->isOnline()) {
            return $this->errorResponse($request, 'Device is currently offline. Remote control requires an online device.');
        }

        if ($device->admin_locked) {
            return $this->errorResponse($request, 'Device is currently locked by an administrator.');
        }

        if (! $device->reportedRemoteControl()) {
            return $this->errorResponse($request, 'Remote control is not available on this device (RustDesk or AccessibilityService is not ready).');
        }

        $admin = auth()->user();
        $requiresApproval = ! $device->hasValidConsent('remote_control');

        $session = DB::transaction(function () use ($device, $admin, $requiresApproval) {
            $hasOpen = RemoteSession::where('device_id', $device->id)
                ->whereIn('status', RemoteSession::OPEN_STATUSES)
                ->lockForUpdate()
                ->exists();

            if ($hasOpen) {
                return null;
            }

            $session = RemoteSession::create([
                'device_id' => $device->id,
                'admin_id' => $admin?->id,
                'status' => 'requested',
                'requested_at' => now(),
            ]);

            DeviceCommand::create([
                'device_id' => $device->id,
                'type' => 'start_remote_session',
                'payload' => [
                    'remote_session_id' => $session->id,
                    'admin_name' => $admin?->name ?? 'Administrator',
                    'requires_approval' => $requiresApproval,
                ],
                'status' => 'pending',
                'issued_by' => $admin?->id,
            ]);

            AuditLogger::log('remote_session.requested', $session, [
                'device_id' => $device->id,
                'device_uid' => $device->device_uid,
                'admin_id' => $admin?->id,
                'admin_name' => $admin?->name,
                'requires_approval' => $requiresApproval,
                'actor' => 'admin',
            ]);

            return $session;
        });

        if (! $session) {
            return $this->errorResponse($request, 'A remote control session is already pending or active on this device.');
        }

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Remote control request sent to device.',
                'session' => $this->buildStatusPayload($session),
            ], Response::HTTP_CREATED);
        }

        return back()->with('status', "Remote control request sent to {$device->name}.");
    }

    /**
     * Poll current status of a remote control session for the admin dashboard.
     */
    public function status(RemoteSession $remoteSession): JsonResponse
    {
        $remoteSession->loadMissing(['device', 'admin']);

        $timeoutSeconds = max(30, (int) config('monitoring.remote_control.approval_timeout', 120));
        if (
            in_array($remoteSession->status, ['requested', 'awaiting_approval'], true)
            && $remoteSession->requested_at
            && $remoteSession->requested_at->lt(now()->subSeconds($timeoutSeconds))
        ) {
            $remoteSession->update([
                'status' => 'timeout',
                'ended_at' => now(),
            ]);

            AuditLogger::log('remote_session.timeout', $remoteSession, [
                'device_id' => $remoteSession->device_id,
                'device_uid' => $remoteSession->device?->device_uid,
                'actor' => 'system',
            ]);
        }

        return response()->json($this->buildStatusPayload($remoteSession));
    }

    /**
     * Admin manually ends a remote control session.
     */
    public function end(Request $request, RemoteSession $remoteSession): RedirectResponse|JsonResponse
    {
        $remoteSession->loadMissing('device');

        if ($remoteSession->isOpen()) {
            $remoteSession->update([
                'status' => 'ended',
                'ended_at' => now(),
            ]);

            AuditLogger::log('remote_session.ended', $remoteSession, [
                'device_id' => $remoteSession->device_id,
                'device_uid' => $remoteSession->device?->device_uid,
                'admin_id' => auth()->id(),
                'admin_name' => auth()->user()?->name,
                'actor' => 'admin',
            ]);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Remote control session ended.',
                'session' => $this->buildStatusPayload($remoteSession),
            ]);
        }

        return back()->with('status', 'Remote control session ended.');
    }

    /**
     * Android agent reports employee approval or denial for a remote session.
     */
    public function respond(Request $request, RemoteSession $remoteSession): JsonResponse
    {
        /** @var Device $device */
        $device = $request->get('device');

        if ($device->platform !== 'windows' || $remoteSession->device_id !== $device->id) {
            return response()->json(['message' => 'Remote session does not belong to this device.'], Response::HTTP_FORBIDDEN);
        }

        $validated = $request->validate([
            'decision' => ['required', 'string', Rule::in(['awaiting_approval', 'approved', 'denied', 'failed'])],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        if (! $remoteSession->isOpen()) {
            return response()->json([
                'message' => 'Remote session is already closed.',
                'status' => $remoteSession->status,
            ], Response::HTTP_CONFLICT);
        }

        $decision = $validated['decision'];

        if ($decision === 'awaiting_approval') {
            if ($remoteSession->status === 'requested') {
                $remoteSession->update(['status' => 'awaiting_approval']);
                AuditLogger::log('remote_session.awaiting_approval', $remoteSession, [
                    'device_id' => $device->id,
                    'device_uid' => $device->device_uid,
                    'actor' => 'device',
                ]);
            }
        } elseif ($decision === 'approved') {
            $nextStatus = filled($remoteSession->rustdesk_id) ? 'active' : 'awaiting_approval';
            $remoteSession->update([
                'status' => $nextStatus,
                'approved_at' => $remoteSession->approved_at ?? now(),
            ]);

            AuditLogger::log('remote_session.approved', $remoteSession, [
                'device_id' => $device->id,
                'device_uid' => $device->device_uid,
                'actor' => 'device',
            ]);
        } elseif ($decision === 'denied') {
            $remoteSession->update([
                'status' => 'denied',
                'ended_at' => now(),
            ]);

            AuditLogger::log('remote_session.denied', $remoteSession, [
                'device_id' => $device->id,
                'device_uid' => $device->device_uid,
                'reason' => $validated['reason'] ?? 'employee_denied',
                'actor' => 'device',
            ]);
        } elseif ($decision === 'failed') {
            $remoteSession->update([
                'status' => 'failed',
                'ended_at' => now(),
            ]);

            AuditLogger::log('remote_session.failed', $remoteSession, [
                'device_id' => $device->id,
                'device_uid' => $device->device_uid,
                'reason' => $validated['reason'] ?? 'agent_failed',
                'actor' => 'device',
            ]);
        }

        return response()->json([
            'status' => $remoteSession->status,
            'remote_session_id' => $remoteSession->id,
        ]);
    }

    /**
     * Windows agent reports RustDesk credentials for the existing Windows command flow.
     */
    public function credentials(Request $request, RemoteSession $remoteSession): JsonResponse
    {
        /** @var Device $device */
        $device = $request->get('device');

        if ($device->platform !== 'windows' || $remoteSession->device_id !== $device->id) {
            return response()->json(['message' => 'Remote session does not belong to this device.'], Response::HTTP_FORBIDDEN);
        }

        if (! $remoteSession->isOpen()) {
            return response()->json([
                'message' => 'Remote session is already closed.',
                'status' => $remoteSession->status,
            ], Response::HTTP_CONFLICT);
        }

        $validated = $request->validate([
            'rustdesk_id' => ['required', 'string', 'max:64'],
            'rustdesk_password' => ['nullable', 'string', 'max:128'],
        ]);

        $remoteSession->update([
            'rustdesk_id' => trim($validated['rustdesk_id']),
            'rustdesk_password' => filled($validated['rustdesk_password'] ?? null)
                ? trim((string) $validated['rustdesk_password'])
                : $remoteSession->rustdesk_password,
            'approved_at' => $remoteSession->approved_at ?? now(),
            'status' => 'active',
        ]);

        AuditLogger::log('remote_session.active', $remoteSession, [
            'device_id' => $device->id,
            'device_uid' => $device->device_uid,
            'rustdesk_id' => $remoteSession->rustdesk_id,
            'actor' => 'device',
        ]);

        return response()->json([
            'status' => $remoteSession->status,
            'remote_session_id' => $remoteSession->id,
        ]);
    }

    public function buildStatusPayload(RemoteSession $session): array
    {
        return [
            'id' => $session->id,
            'device_id' => $session->device_id,
            'status' => $session->status,
            'status_label' => $session->status_label,
            'rustdesk_id' => $session->rustdesk_id,
            'rustdesk_password' => $session->status === 'active' ? $session->rustdesk_password : null,
            'requested_at' => $session->requested_at?->toIso8601String(),
            'approved_at' => $session->approved_at?->toIso8601String(),
            'ended_at' => $session->ended_at?->toIso8601String(),
            'status_url' => route('admin.remote-session.status', $session),
            'end_url' => route('admin.remote-session.end', $session),
        ];
    }

    protected function errorResponse(Request $request, string $message): RedirectResponse|JsonResponse
    {
        if ($request->expectsJson()) {
            return response()->json(['message' => $message], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return back()->with('error', $message);
    }
}
