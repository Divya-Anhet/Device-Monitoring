<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ReassignDeviceRequest;
use App\Http\Requests\Admin\StoreDeviceRequest;
use App\Models\Device;
use App\Models\Employee;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

class DeviceController extends Controller
{
    /**
     * Display a listing of registered devices.
     */
    public function index(Request $request): View
    {
        $search = $request->input('search');
        $platform = $request->input('platform');
        $status = $request->input('status');

        $devices = Device::with('employee')
            ->search($search)
            ->when(in_array($platform, ['windows', 'android'], true), function ($query) use ($platform) {
                $query->where('devices.platform', $platform);
            })
            ->when(in_array($status, ['pending', 'enrolled', 'revoked'], true), function ($query) use ($status) {
                $query->where('devices.status', $status);
            })
            ->latest('devices.id')
            ->paginate(10)
            ->withQueryString();

        $counts = [
            'total' => Device::count(),
            'enrolled' => Device::where('status', 'enrolled')->count(),
            'pending' => Device::where('status', 'pending')->count(),
            'revoked' => Device::where('status', 'revoked')->count(),
        ];

        return view('admin.devices.index', compact('devices', 'search', 'platform', 'status', 'counts'));
    }

    /**
     * Show the form for provisioning a new device enrollment.
     */
    public function create(Request $request): View
    {
        $employees = Employee::where('status', 'active')->orderBy('name')->get();
        $selectedEmployeeId = $request->query('employee_id');

        return view('admin.devices.create', compact('employees', 'selectedEmployeeId'));
    }

    /**
     * Store a newly provisioned device and generate secure enrollment token.
     */
    public function store(StoreDeviceRequest $request): RedirectResponse
    {
        $plainEnrollmentToken = 'ENROLL-' . strtoupper(Str::random(4)) . '-' . strtoupper(Str::random(4)) . '-' . strtoupper(Str::random(4));

        $device = DB::transaction(function () use ($request, $plainEnrollmentToken) {
            $createdDevice = Device::create([
                'device_uid' => Device::generateUid(),
                'employee_id' => $request->employee_id,
                'name' => $request->name,
                'platform' => $request->platform,
                'serial_number' => $request->serial_number,
                'enrollment_token_hash' => hash('sha256', $plainEnrollmentToken),
                'enrollment_token_expires_at' => now()->addHours(48),
                'status' => 'pending',
            ]);

            // Track initial assignment history record
            $createdDevice->assignments()->create([
                'employee_id' => $createdDevice->employee_id,
                'previous_employee_id' => null,
                'assigned_by' => auth()->id(),
                'assigned_at' => now(),
                'notes' => 'Initial device provisioning and employee assignment.',
            ]);

            AuditLogger::log('device_provisioned', $createdDevice, [
                'device_uid' => $createdDevice->device_uid,
                'name' => $createdDevice->name,
                'platform' => $createdDevice->platform,
                'employee_id' => $createdDevice->employee_id,
            ]);

            return $createdDevice;
        });

        return redirect()
            ->route('admin.devices.show', $device)
            ->with([
                'status' => "Device [{$device->device_uid}] provisioned successfully. Share the enrollment token with the employee or agent installer.",
                'plain_enrollment_token' => $plainEnrollmentToken,
            ]);
    }

    /**
     * Display the specified device details.
     */
    public function show(Device $device): View
    {
        $device->load([
            'employee',
            'assignments.employee',
            'assignments.previousEmployee',
            'assignments.assigner',
            'installedApplications',
        ]);

        $activeEmployees = Employee::where('status', 'active')
            ->where('id', '!=', $device->employee_id)
            ->orderBy('name')
            ->get();

        return view('admin.devices.show', compact('device', 'activeEmployees'));
    }

    /**
     * Reassign an active or pending device to another active employee.
     */
    public function reassign(ReassignDeviceRequest $request, Device $device): RedirectResponse
    {
        if ($device->isRevoked()) {
            return back()->with('error', 'Cannot reassign a revoked device. Re-enroll the device first.');
        }

        $newEmployee = Employee::findOrFail($request->employee_id);

        if (! $newEmployee->isActive()) {
            return back()->withErrors(['employee_id' => 'The selected employee is not active and cannot be assigned a device.']);
        }

        DB::transaction(function () use ($device, $newEmployee, $request) {
            $previousEmployeeId = $device->employee_id;

            // End any currently active assignment record
            $device->assignments()
                ->whereNull('ended_at')
                ->update(['ended_at' => now()]);

            // Update the device record to point to the new employee
            $device->update(['employee_id' => $newEmployee->id]);

            // Create new assignment record in history
            $device->assignments()->create([
                'employee_id' => $newEmployee->id,
                'previous_employee_id' => $previousEmployeeId,
                'assigned_by' => auth()->id(),
                'assigned_at' => now(),
                'notes' => $request->notes ?: 'Device reassigned by administrator.',
            ]);

            AuditLogger::log('device_reassigned', $device, [
                'device_uid' => $device->device_uid,
                'previous_employee_id' => $previousEmployeeId,
                'new_employee_id' => $newEmployee->id,
            ]);
        });

        return back()->with('status', "Device [{$device->device_uid}] successfully reassigned to {$newEmployee->name}.");
    }

    /**
     * Revoke an enrolled or pending device.
     */
    public function revoke(Device $device): RedirectResponse
    {
        $device->update([
            'status' => 'revoked',
            'api_token_hash' => null,
            'enrollment_token_hash' => null,
            'enrollment_token_expires_at' => null,
        ]);

        AuditLogger::log('device_revoked', $device, [
            'device_uid' => $device->device_uid,
            'name' => $device->name,
        ]);

        return back()->with('status', "Device [{$device->device_uid}] has been revoked. All agent authentication credentials have been invalidated.");
    }
}
