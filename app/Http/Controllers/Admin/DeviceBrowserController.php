<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

class DeviceBrowserController extends Controller
{
    public function show(Request $request, Device $device): View
    {
        $type = $request->query('type') === 'download' ? 'download' : 'visit';
        $events = DB::table('device_browser_events as events')
            ->leftJoin('employees', 'employees.id', '=', 'events.employee_id')
            ->where('events.device_id', $device->id)
            ->where('events.type', $type)
            ->select('events.*', 'employees.name as employee_name')
            ->orderByDesc('events.occurred_at')
            ->orderByDesc('events.id')
            ->paginate(25)
            ->appends(['type' => $type]);

        return view('admin.devices.browser', compact('device', 'type', 'events'));
    }

    public function issueToken(Device $device): RedirectResponse
    {
        $token = DB::transaction(function () use ($device) {
            $current = Device::whereKey($device->id)->lockForUpdate()->firstOrFail();
            abort_unless($current->isEnrolled() && $current->employee_id && $current->api_token_hash, 409);

            $token = 'browser_' . Str::random(48);
            $current->update(['browser_token_hash' => $current->hashBrowserToken($token)]);
            AuditLogger::log('device_browser_key_issued', $current);

            return $token;
        });

        return redirect()->route('admin.devices.browser', $device)->with('browser_token', $token);
    }

    public function revokeToken(Device $device): RedirectResponse
    {
        DB::transaction(function () use ($device) {
            Device::whereKey($device->id)->update(['browser_token_hash' => null]);
            AuditLogger::log('device_browser_key_revoked', $device);
        });

        return redirect()->route('admin.devices.browser', $device)->with('status', 'Browser reporting key revoked.');
    }
}
