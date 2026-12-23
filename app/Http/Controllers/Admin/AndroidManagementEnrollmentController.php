<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AndroidManagementEnrollment;
use App\Models\Device;
use App\Services\AndroidProvisioningService;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AndroidManagementEnrollmentController extends Controller
{
    public function show(Request $request, Device $device): Response
    {
        return $this->page($device, $this->authorized($request, $device));
    }

    public function issue(Request $request, Device $device, AndroidProvisioningService $provisioning): Response
    {
        $this->authorized($request, $device);
        abort_unless($request->isSecure() && $provisioning->canIssueManagedQr(), 503, 'Configure HTTPS and the signed Android APK before issuing a ticket.');

        $token = 'DPC-'.Str::random(48);
        $management = DB::transaction(function () use ($request, $device, $token) {
            $current = Device::lockForUpdate()->findOrFail($device->id);
            $management = $this->authorized($request, $current);
            abort_if($current->isRevoked(), 409, 'This device has been revoked.');
            $management->update([
                'ticket_hash' => hash('sha256', $token),
                'ticket_expires_at' => now()->addMinutes(15),
                'ticket_issued_by' => $request->user()->id,
            ]);
            AuditLogger::log('android_management.ticket_issued', $current, ['organization_id' => $management->organization_id]);

            return $management;
        });

        return $this->page($device, $management, $token, $provisioning->managedJson($token));
    }

    private function authorized(Request $request, Device $device): AndroidManagementEnrollment
    {
        abort_unless(config('android_management.enabled') && $device->platform === 'android', 404);
        $management = AndroidManagementEnrollment::find($device->id);
        abort_unless($management?->permits($request->user()), 404);

        return $management;
    }

    private function page(Device $device, AndroidManagementEnrollment $management, ?string $token = null, ?string $qr = null): Response
    {
        return response()->view('admin.devices.android-management', compact('device', 'management', 'token', 'qr'))
            ->header('Cache-Control', 'no-store, private')
            ->header('Referrer-Policy', 'no-referrer');
    }
}
