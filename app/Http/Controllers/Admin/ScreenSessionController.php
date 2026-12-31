<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\ScreenSession;
use App\Models\DeviceSupportConsent;
use App\Services\AndroidPolicySync;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

class ScreenSessionController extends Controller
{
    /**
     * Request an authorized, employee-consented screen view session.
     */
    public function store(Request $request, Device $device): RedirectResponse|JsonResponse
    {
        if (! $device->isEnrolled()) {
            return $this->errorResponse($request, 'Screen viewing is only available for enrolled devices.');
        }

        if (! $device->isOnline()) {
            return $this->errorResponse($request, 'Device is currently offline. Screen viewing can only be requested for online devices.');
        }

        if ($device->admin_locked) {
            return $this->errorResponse($request, 'Device is currently locked by an administrator.');
        }

        $captureBlocked = false;
        if ($device->platform === 'android') {
            $observed = $device->commands()->where('type', AndroidPolicySync::COMMAND)->whereNotNull('completed_at')
                ->latest('id')->value('result_message');
            $captureBlocked = ($device->capabilities['screen_capture_blocked'] ?? false)
                || (data_get(json_decode($observed ?? '', true), 'observed.disable_screen_capture') === true);
        }
        if ($captureBlocked) {
            return $this->errorResponse($request, 'Screen viewing is unavailable while the Android screen capture policy is active.');
        }
        if (! $device->reportedScreenView()) {
            return $this->errorResponse($request, 'Screen viewing is unavailable. The Android agent must report readiness.');
        }
        $consent = $device->platform === 'android' ? DeviceSupportConsent::currentFor($device) : null;
        if ($device->platform === 'android' && ! $consent) {
            return $this->errorResponse($request, 'The employee must accept the Android remote support notice first.');
        }

        $admin = auth()->user();
        $requiresConsent = $device->platform !== 'android' && $admin?->isSuperAdmin() && $request->has('requires_consent')
            ? $request->boolean('requires_consent')
            : true;

        $result = DB::transaction(function () use ($device, $admin, $requiresConsent, $consent) {
            Device::lockForUpdate()->findOrFail($device->id);
            $hasOpen = ScreenSession::where('device_id', $device->id)
                ->whereIn('status', ['requested', 'active'])
                ->lockForUpdate()
                ->exists();

            if ($hasOpen) {
                return null;
            }

            $session = ScreenSession::create([
                'device_id' => $device->id,
                'requested_by' => $admin?->id,
                'status' => 'requested',
                'requires_consent' => $requiresConsent,
                'support_consent_id' => $consent?->id,
                'requested_at' => now(),
            ]);

            AuditLogger::log('screen.request', $session, [
                'device_id' => $device->id,
                'device_uid' => $device->device_uid,
                'admin_name' => $admin?->name,
                'requires_consent' => $requiresConsent,
                'consent_bypassed_by_admin' => ! $requiresConsent,
            ]);

            return $session;
        });

        if (! $result) {
            return $this->errorResponse($request, 'A screen viewing session is already pending or active on this device.');
        }

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Screen viewing request sent to employee.',
                'session_id' => $result->id,
                'redirect_url' => route('admin.screen-sessions.show', $result),
            ], Response::HTTP_CREATED);
        }

        return redirect()
            ->route('admin.screen-sessions.show', $result)
            ->with('status', "Screen viewing request sent to {$device->name}.");
    }

    /**
     * Render the admin screen viewer page.
     */
    public function show(ScreenSession $session): View
    {
        $session->load(['device.employee', 'requester']);

        return view('admin.screen-sessions.show', [
            'session' => $session,
            'initialStatus' => $this->buildStatusPayload($session),
            'frameIntervalMs' => ScreenSession::frameIntervalMs($session->device?->platform),
        ]);
    }

    /**
     * Return live session status JSON for viewer polling.
     */
    public function status(ScreenSession $session): JsonResponse
    {
        return response()->json($this->buildStatusPayload($session));
    }

    /**
     * Serve the latest JPEG frame for an active screen viewing session.
     */
    public function frame(ScreenSession $session): HttpResponse
    {
        $bytes = DB::transaction(function () use ($session) {
            $current = ScreenSession::with('device')->lockForUpdate()->findOrFail($session->id);
            $device = $current->device;
            abort_unless($current->status === 'active' && $current->started_at && (int) $current->frame_count > 0
                && $current->secondsRemaining() !== 0 && $device?->isEnrolled() && ! $device->admin_locked, 404);
            if ($device->platform === 'android') {
                abort_unless($current->support_consent_id !== null
                    && $current->support_consent_id === DeviceSupportConsent::currentFor($device)?->id, 404);
            }

            $path = $current->frameStoragePath();
            abort_unless(Storage::disk('local')->exists($path), 404, 'No frame available.');

            return Storage::disk('local')->get($path);
        });

        return response($bytes, Response::HTTP_OK, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
        ]);
    }

    /**
     * Stop a requested or active screen viewing session.
     */
    public function stop(Request $request, ScreenSession $session): RedirectResponse|JsonResponse
    {
        $session = DB::transaction(function () use ($session) {
            $locked = ScreenSession::with('device')->lockForUpdate()->findOrFail($session->id);
            if ($locked->isOpen()) {
                $locked->closeSession('ended', 'admin_stopped');

                AuditLogger::log('screen.stop', $locked, [
                    'device_id' => $locked->device_id,
                    'device_uid' => $locked->device?->device_uid,
                    'admin_name' => auth()->user()?->name,
                ]);
            }

            return $locked;
        });

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Screen viewing session stopped.',
                'status' => $session->status,
                'end_reason' => $session->end_reason,
            ]);
        }

        return back()->with('status', 'Screen viewing session stopped.');
    }

    protected function buildStatusPayload(ScreenSession $session): array
    {
        $timezone = config('app.timezone', 'UTC');
        $hasFrame = $session->status === 'active' && (int) $session->frame_count > 0
            && Storage::disk('local')->exists($session->frameStoragePath());
        $streamState = $session->clientStatus();
        if ($streamState === 'active') {
            $freshFor = max(8, (int) ceil(ScreenSession::frameIntervalMs($session->device?->platform) / 1000) * 3);
            $elapsed = now()->getTimestamp() - ($session->last_frame_at ?? $session->started_at ?? $session->updated_at)->getTimestamp();
            $streamState = match (true) {
                $hasFrame && $elapsed < $freshFor => 'streaming',
                $hasFrame || $elapsed >= 20 => 'interrupted',
                default => 'waiting_for_frame',
            };
        }

        return [
            'id' => $session->id,
            'status' => $session->clientStatus(),
            'status_label' => match ($streamState) {
                'waiting_for_frame' => 'Consent granted, waiting for first frame',
                'interrupted' => 'Stream interrupted',
                default => $session->status_label,
            },
            'stream_state' => $streamState,
            'end_reason' => $session->end_reason,
            'end_reason_label' => $session->end_reason_label,
            'frame_count' => (int) $session->frame_count,
            'first_frame_at' => $session->first_frame_at?->copy()->timezone($timezone)->toIso8601String(),
            'first_frame_at_formatted' => \App\Support\DashboardTime::format($session->first_frame_at),
            'last_frame_at' => $session->last_frame_at?->copy()->timezone($timezone)->toIso8601String(),
            'last_frame_at_formatted' => \App\Support\DashboardTime::format($session->last_frame_at),
            'seconds_remaining' => $session->secondsRemaining(),
            'has_frame' => $hasFrame,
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
