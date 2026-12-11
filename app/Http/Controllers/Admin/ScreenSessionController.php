<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\ScreenSession;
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
        if ($device->platform === 'android') {
            return $this->errorResponse($request, 'Screen viewing is not supported on Android yet (Phase B).');
        }

        if (! $device->isEnrolled()) {
            return $this->errorResponse($request, 'Screen viewing is only available for enrolled devices.');
        }

        if (! $device->isOnline()) {
            return $this->errorResponse($request, 'Device is currently offline. Screen viewing can only be requested for online devices.');
        }

        if ($device->admin_locked) {
            return $this->errorResponse($request, 'Device is currently locked by an administrator.');
        }

        $admin = auth()->user();
        $requiresConsent = $admin?->isSuperAdmin() && $request->has('requires_consent')
            ? $request->boolean('requires_consent')
            : true;

        $result = DB::transaction(function () use ($device, $admin, $requiresConsent) {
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
            'frameIntervalMs' => max(1, (int) config('monitoring.screen_view.frame_interval', 2)) * 1000,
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
        $path = $session->frameStoragePath();

        if (! Storage::disk('local')->exists($path)) {
            abort(Response::HTTP_NOT_FOUND, 'No frame available.');
        }

        $bytes = Storage::disk('local')->get($path);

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
        if ($session->isOpen()) {
            $session->loadMissing('device');
            $session->closeSession('ended', 'admin_stopped');

            AuditLogger::log('screen.stop', $session, [
                'device_id' => $session->device_id,
                'device_uid' => $session->device?->device_uid,
                'admin_name' => auth()->user()?->name,
            ]);
        }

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

        return [
            'id' => $session->id,
            'status' => $session->status,
            'status_label' => $session->status_label,
            'end_reason' => $session->end_reason,
            'end_reason_label' => $session->end_reason_label,
            'frame_count' => (int) $session->frame_count,
            'last_frame_at' => $session->last_frame_at?->copy()->timezone($timezone)->toIso8601String(),
            'last_frame_at_formatted' => $session->last_frame_at?->copy()->timezone($timezone)->format('M d, Y H:i:s'),
            'seconds_remaining' => $session->secondsRemaining(),
            'has_frame' => Storage::disk('local')->exists($session->frameStoragePath()),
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
