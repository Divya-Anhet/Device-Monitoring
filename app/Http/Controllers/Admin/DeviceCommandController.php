<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\IssueDeviceCommandRequest;
use App\Models\Device;
use App\Models\DeviceCommand;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;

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

        // Reject if a pending or sent command of the same type already exists for the device
        $existing = DeviceCommand::where('device_id', $device->id)
            ->where('type', $type)
            ->whereIn('status', ['pending', 'sent'])
            ->exists();

        if ($existing) {
            return back()->with('error', "A '{$type}' command is already pending or sent for this device.");
        }

        $command = DeviceCommand::create([
            'device_id' => $device->id,
            'type' => $type,
            'status' => 'pending',
            'issued_by' => auth()->id(),
        ]);

        AuditLogger::log('command_issued', $command, [
            'device_id' => $device->id,
            'device_uid' => $device->device_uid,
            'type' => $type,
        ]);

        return back()->with('status', "Command '{$type}' has been queued for {$device->name}.");
    }
}
