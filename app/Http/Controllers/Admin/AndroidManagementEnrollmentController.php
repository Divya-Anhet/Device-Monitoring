<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AndroidManagementEnrollment;
use App\Models\Device;
use App\Services\AndroidManagementAuthorization;
use App\Services\AndroidProvisioningService;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AndroidManagementEnrollmentController extends Controller
{
    public function __construct(
        private AndroidManagementAuthorization $authorization,
        private AndroidProvisioningService $provisioning,
    ) {}

    public function show(Request $request, Device $device): Response
    {
        abort_unless(config('android_management.enabled') && $device->platform === 'android', 404);
        $management = AndroidManagementEnrollment::find($device->id);
        if ($management) {
            abort_unless($management->permits($request->user()), 404);
        } else {
            abort_if($device->isRevoked() || $this->authorization->organizations($request->user())->isEmpty(), 404);
        }

        return $this->page($request, $device, $management);
    }

    public function authorizeDevice(Request $request, Device $device): RedirectResponse
    {
        $input = $request->validate(['organization_id' => ['required', 'uuid']]);
        $this->authorization->authorize($device, $request->user(), $input['organization_id']);

        return redirect()->route('admin.devices.android-management', $device)
            ->with('status', 'Android management authorized. Issue a ticket when the device is ready.');
    }

    public function revoke(Request $request, Device $device): RedirectResponse
    {
        $this->authorized($request, $device);
        $request->validate(['confirm' => ['accepted']]);
        $this->authorization->revoke($device, $request->user());

        return redirect()->route('admin.devices.android-management', $device)
            ->with('status', 'Management authorization revoked. Any outstanding ticket was canceled.');
    }

    public function reauthorize(Request $request, Device $device): RedirectResponse
    {
        $this->authorized($request, $device);
        $request->validate(['confirm' => ['accepted']]);
        $this->authorization->reauthorize($device, $request->user());

        return redirect()->route('admin.devices.android-management', $device)
            ->with('status', 'Recovery authorized. Issue a fresh ticket to recover this device.');
    }

    public function returnToStandard(Request $request, Device $device): RedirectResponse
    {
        $this->authorized($request, $device);
        abort_unless($request->isSecure(), 403);
        $request->validate(['confirm_no_device_owner' => ['accepted']]);
        $code = $this->authorization->returnToStandardMonitoring($device, $request->user());

        return redirect()->route('admin.devices.show', $device)->with([
            'status' => 'Standard Monitoring recovery prepared. Enter the new code in Device Agent.',
            'plain_enrollment_token' => $code,
        ]);
    }

    public function issue(Request $request, Device $device): Response
    {
        $management = $this->authorized($request, $device);
        abort_if($management->isStandardMonitoring(), 409, 'This device is authorized for Standard Monitoring only.');
        abort_if($device->isRevoked() || $management->state === 'revoked', 409, 'Use the explicit management recovery action first.');
        if ($this->provisioning->readinessIssues($request->isSecure()) !== []) {
            return $this->page($request, $device, $management, status: 503);
        }

        $token = 'DPC-'.Str::random(48);
        $management = DB::transaction(function () use ($request, $device, $token) {
            $current = Device::lockForUpdate()->findOrFail($device->id);
            $management = $this->authorized($request, $current);
            abort_if($management->isStandardMonitoring(), 409, 'This device is authorized for Standard Monitoring only.');
            abort_if($current->isRevoked() || $management->state === 'revoked', 409, 'Use the explicit management recovery action first.');
            $management->update([
                'ticket_hash' => hash('sha256', $token),
                'ticket_expires_at' => now()->addMinutes(15),
                'ticket_issued_by' => $request->user()->id,
            ]);
            AuditLogger::log('android_management.ticket_issued', $current, ['organization_id' => $management->organization_id]);

            return $management;
        });

        return $this->page($request, $device, $management, $token);
    }

    private function authorized(Request $request, Device $device): AndroidManagementEnrollment
    {
        abort_unless(config('android_management.enabled') && $device->platform === 'android', 404);
        $management = AndroidManagementEnrollment::find($device->id);
        abort_unless($management?->permits($request->user()), 404);

        return $management;
    }

    private function page(Request $request, Device $device, ?AndroidManagementEnrollment $management, ?string $token = null, int $status = 200): Response
    {
        $organizations = $management ? collect() : $this->authorization->organizations($request->user());
        $organizationName = $management
            ? DB::table('android_management_organizations')->where('id', $management->organization_id)->value('name')
            : null;
        $readinessIssues = $this->provisioning->readinessIssues($request->isSecure());
        $qr = $token ? $this->provisioning->managedJson($token) : null;
        $standardMonitoringBlock = $management && ! $management->isStandardMonitoring()
            ? $this->authorization->standardMonitoringBlockReason($device, $management) : null;

        return response()->view('admin.devices.android-management', compact(
            'device', 'management', 'organizations', 'organizationName', 'token', 'qr', 'readinessIssues', 'standardMonitoringBlock',
        ), $status)->header('Cache-Control', 'no-store, private')->header('Referrer-Policy', 'no-referrer');
    }
}
