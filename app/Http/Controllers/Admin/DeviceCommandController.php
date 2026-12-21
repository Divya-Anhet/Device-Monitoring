<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\IssueDeviceCommandRequest;
use App\Models\Device;
use App\Models\DeviceCommand;
use App\Models\ScreenSession;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;

class DeviceCommandController extends Controller
{
    /**
     * Issue a command to an enrolled, online device.
     */
    public function store(IssueDeviceCommandRequest $request, Device $device): RedirectResponse
    {
        if (! $device->isEnrolled()) {
            return back()->with('error', 'Commands can only be sent to enrolled devices.');
        }

        if (! $device->isOnline()) {
            return back()->with('error', 'Device is currently offline. Commands can only be sent to online devices.');
        }

        $type = $request->validated('type');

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
        $payload = $type === 'update_server_url'
            ? ['server_url' => rtrim((string) $request->validated('server_url'), '/')]
            : null;

        DB::transaction(function () use ($device, $type, $admin, $payload) {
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
            ]);

            AuditLogger::log("device.{$type}", $command, [
                'device_id' => $device->id,
                'device_uid' => $device->device_uid,
                'type' => $type,
                'admin_name' => $admin?->name,
            ]);
        });

        return back()->with('status', "Command '{$type}' has been queued for {$device->name}.");
    }
}
