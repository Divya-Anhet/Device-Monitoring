<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\IssueDeviceCommandRequest;
use App\Models\AndroidManagementEnrollment;
use App\Models\Device;
use App\Models\DeviceCommand;
use App\Models\ManagedApp;
use App\Models\ScreenSession;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class DeviceCommandController extends Controller
{
    /**
     * Issue a command to an enrolled, online device.
     */
    public function store(IssueDeviceCommandRequest $request, Device $device): RedirectResponse|JsonResponse
    {
        $type = $request->validated('type');

        $management = AndroidManagementEnrollment::find($device->id);
        if ($management) {
            abort_unless($management->permits($request->user()), 404);
            abort_if(in_array($type, ['install_app', 'uninstall_app', 'wipe'], true), 403,
                'Enterprise app deployment and wipe are disabled during the provisioning pilot.');
        }

        if ($type === 'wipe' && ! config('monitoring.wipe.enabled', false)) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'Wipe Device is temporarily disabled.',
                ], Response::HTTP_SERVICE_UNAVAILABLE);
            }

            return back()->with('error', 'Wipe Device is temporarily disabled.');
        }

        if (! $device->isEnrolled()) {
            return back()->with('error', 'Commands can only be sent to enrolled devices.');
        }

        if (! $device->isOnline()) {
            return back()->with('error', 'Device is currently offline. Commands can only be sent to online devices.');
        }

        if ($type === 'restart' && ! $device->supportsRestart()) {
            return back()->with('error', 'Remote restart requires an updated Android agent provisioned as Device Owner.');
        }

        if ($type === 'lock' && $device->admin_locked) {
            return back()->with('error', 'Device is already locked by an administrator.');
        }

        if ($type === 'unlock' && ! $device->admin_locked) {
            return back()->with('error', 'Device is not currently locked by an administrator.');
        }

        // Reject if a pending or sent command of the same type already exists for the device
        $existing = DeviceCommand::where('device_id', $device->id)
            ->where('type', $type)
            ->whereIn('status', ['pending', 'sent'])
            ->exists();

        if ($existing) {
            return back()->with('error', "A '{$type}' command is already pending or sent for this device.");
        }

        $admin = auth()->user();
        $payload = null;
        $expiresAt = null;

        if ($type === 'update_server_url') {
            $payload = ['server_url' => rtrim((string) $request->validated('server_url'), '/')];
        } elseif ($type === 'wipe') {
            if (! $admin || ! $admin->isSuperAdmin()) {
                return back()->with('error', 'Only super administrators can issue a device wipe.');
            }
            if (trim((string) $request->validated('confirm_device_name')) !== (string) $device->name) {
                return back()->with('error', 'Device name confirmation did not match.');
            }
            $ttl = max(60, (int) config('monitoring.wipe.ttl_seconds', 3600));
            $expiresAt = now()->addSeconds($ttl);
            $payload = [
                'expires_at' => $expiresAt->toIso8601String(),
                'ttl_seconds' => $ttl,
            ];
        } elseif (in_array($type, ['install_app', 'uninstall_app'], true)) {
            $managedApp = ManagedApp::whereNull('organization_id')->find($request->validated('managed_app_id'));
            if (! $managedApp || $managedApp->platform !== $device->platform) {
                return back()->with('error', 'Selected managed app is not compatible with this device platform.');
            }
            if (ManagedApp::isProtectedAgentPackage($managedApp->package_id)) {
                return back()->with('error', 'The monitoring agent itself cannot be targeted by managed app commands.');
            }
            $payload = [
                'managed_app_id' => $managedApp->id,
                'name' => $managedApp->name,
                'package_id' => $managedApp->package_id,
                'version' => $managedApp->version,
                'download_url' => $managedApp->download_url,
                'sha256' => strtolower($managedApp->sha256),
                'silent_args' => $managedApp->silent_args,
            ];
        }

        DB::transaction(function () use ($device, $type, $admin, $payload, $expiresAt) {
            if ($type === 'lock') {
                $device->update([
                    'admin_locked' => true,
                    'admin_locked_at' => now(),
                    'admin_locked_by' => $admin?->id,
                ]);

                // End any active or requested screen viewing sessions immediately
                $openScreenSessions = ScreenSession::with('requester')
                    ->where('device_id', $device->id)
                    ->whereIn('status', ['requested', 'active'])
                    ->get();

                foreach ($openScreenSessions as $screenSession) {
                    $screenSession->closeSession('ended', 'lock_active');

                    AuditLogger::log('screen.end', $screenSession, [
                        'device_id' => $device->id,
                        'device_uid' => $device->device_uid,
                        'reason' => 'lock_active',
                        'admin_name' => $admin?->name ?? $screenSession->requester?->name,
                    ]);
                }
            } elseif ($type === 'unlock') {
                $device->update([
                    'admin_locked' => false,
                    'admin_locked_at' => null,
                    'admin_locked_by' => null,
                ]);
            }

            $command = DeviceCommand::create([
                'device_id' => $device->id,
                'type' => $type,
                'payload' => $payload,
                'status' => 'pending',
                'issued_by' => $admin?->id,
                'expires_at' => $expiresAt,
            ]);

            AuditLogger::log("device.{$type}", $command, [
                'device_id' => $device->id,
                'device_uid' => $device->device_uid,
                'type' => $type,
                'admin_name' => $admin?->name,
                'managed_app_id' => $payload['managed_app_id'] ?? null,
                'package_id' => $payload['package_id'] ?? null,
            ]);
        });

        return back()->with('status', "Command '{$type}' has been queued for {$device->name}.");
    }
}
