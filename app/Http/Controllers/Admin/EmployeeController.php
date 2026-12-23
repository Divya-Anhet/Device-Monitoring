<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreEmployeeRequest;
use App\Http\Requests\Admin\UpdateEmployeeRequest;
use App\Models\Employee;
use App\Models\Scopes\OrganizationDeviceScope;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class EmployeeController extends Controller
{
    /**
     * Display a listing of employees.
     */
    public function index(Request $request): View
    {
        $search = $request->input('search');
        $status = $request->input('status');

        $employees = Employee::query()
            ->search($search)
            ->when(in_array($status, ['active', 'inactive'], true), function ($query) use ($status) {
                $query->where('status', $status);
            })
            ->latest('id')
            ->paginate(10)
            ->withQueryString();

        $counts = [
            'total' => Employee::count(),
            'active' => Employee::where('status', 'active')->count(),
            'inactive' => Employee::where('status', 'inactive')->count(),
        ];

        return view('admin.employees.index', compact('employees', 'search', 'status', 'counts'));
    }

    /**
     * Show the form for creating a new employee.
     */
    public function create(): View
    {
        return view('admin.employees.create');
    }

    /**
     * Store a newly created employee in storage.
     */
    public function store(StoreEmployeeRequest $request): RedirectResponse
    {
        $employee = Employee::create($request->validated());

        AuditLogger::log('employee_created', $employee, [
            'employee_id' => $employee->employee_id,
            'name' => $employee->name,
            'email' => $employee->email,
        ]);

        return redirect()
            ->route('admin.employees.show', $employee)
            ->with('status', "Employee [{$employee->employee_id}] created successfully.");
    }

    /**
     * Display the specified employee details.
     */
    public function show(Employee $employee): View
    {
        $employee->load('devices');

        return view('admin.employees.show', compact('employee'));
    }

    /**
     * Show the form for editing the specified employee.
     */
    public function edit(Employee $employee): View
    {
        return view('admin.employees.edit', compact('employee'));
    }

    /**
     * Update the specified employee in storage.
     */
    public function update(UpdateEmployeeRequest $request, Employee $employee): RedirectResponse
    {
        $this->authorizeEmployeeChanges($employee);
        $employee->update($request->validated());

        AuditLogger::log('employee_updated', $employee, [
            'employee_id' => $employee->employee_id,
            'name' => $employee->name,
            'email' => $employee->email,
        ]);

        return redirect()
            ->route('admin.employees.show', $employee)
            ->with('status', "Employee [{$employee->employee_id}] updated successfully.");
    }

    /**
     * Toggle the active/inactive status of the employee.
     */
    public function toggleStatus(Employee $employee): RedirectResponse
    {
        $this->authorizeEmployeeChanges($employee);
        $newStatus = $employee->status === 'active' ? 'inactive' : 'active';
        $employee->update(['status' => $newStatus]);

        AuditLogger::log('employee_status_toggled', $employee, [
            'employee_id' => $employee->employee_id,
            'new_status' => $newStatus,
        ]);

        $statusLabel = ucfirst($newStatus);

        return back()->with('status', "Employee [{$employee->employee_id}] has been marked as {$statusLabel}.");
    }

    /**
     * Remove the specified employee from storage if no non-revoked devices remain assigned.
     */
    public function destroy(Employee $employee): RedirectResponse
    {
        $this->authorizeEmployeeChanges($employee);
        if ($employee->devices()->where('status', '!=', 'revoked')->exists()) {
            return back()->with('error', 'Reassign or revoke devices first.');
        }

        $employeeUid = $employee->employee_id;
        $meta = [
            'employee_id' => $employee->employee_id,
            'name' => $employee->name,
            'email' => $employee->email,
        ];

        $employee->delete();

        AuditLogger::log('employee.delete', $employee, $meta);

        return redirect()
            ->route('admin.employees.index')
            ->with('status', "Employee [{$employeeUid}] deleted successfully.");
    }

    private function authorizeEmployeeChanges(Employee $employee): void
    {
        abort_if($employee->devices()->withoutGlobalScope(OrganizationDeviceScope::class)
            ->whereIn('devices.id', OrganizationDeviceScope::hiddenDeviceIds(auth()->id()))
            ->exists(), 404);
    }
}
