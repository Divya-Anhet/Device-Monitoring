<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Device;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EmployeeManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create([
            'role' => 'super_admin',
        ]);
    }

    public function test_unauthenticated_user_cannot_access_employee_pages(): void
    {
        $response = $this->get('/admin/employees');
        $response->assertRedirect('/admin/login');

        $response = $this->get('/admin/employees/create');
        $response->assertRedirect('/admin/login');
    }

    public function test_non_admin_user_cannot_access_employee_pages(): void
    {
        $regularUser = User::factory()->create([
            'role' => 'employee',
        ]);

        $response = $this->actingAs($regularUser)->get('/admin/employees');
        $response->assertForbidden();

        $response = $this->actingAs($regularUser)->get('/admin/employees/create');
        $response->assertForbidden();
    }

    public function test_super_admin_can_view_employee_list(): void
    {
        $employee = Employee::factory()->create([
            'name' => 'John Doe',
            'employee_id' => 'EMP-001',
        ]);

        $response = $this->actingAs($this->admin)->get('/admin/employees');

        $response->assertStatus(200);
        $response->assertSee('Employee Directory');
        $response->assertSee('John Doe');
        $response->assertSee('EMP-001');
    }

    public function test_super_admin_can_view_create_employee_page(): void
    {
        $response = $this->actingAs($this->admin)->get('/admin/employees/create');

        $response->assertStatus(200);
        $response->assertSee('Register New Employee');
        $response->assertSee('Save Employee');
    }

    public function test_super_admin_can_create_a_valid_employee(): void
    {
        $employeeData = [
            'employee_id' => 'EMP-1001',
            'name' => 'Alice Johnson',
            'email' => 'alice@company.com',
            'department' => 'Engineering',
            'designation' => 'Lead Software Engineer',
            'contact_number' => '+1 555-0101',
            'status' => 'active',
            'joining_date' => '2024-01-15',
        ];

        $response = $this->actingAs($this->admin)->post('/admin/employees', $employeeData);

        $this->assertDatabaseHas('employees', [
            'employee_id' => 'EMP-1001',
            'email' => 'alice@company.com',
            'name' => 'Alice Johnson',
            'status' => 'active',
        ]);

        $employee = Employee::where('employee_id', 'EMP-1001')->first();
        $response->assertRedirect(route('admin.employees.show', $employee));
        $response->assertSessionHas('status');
    }

    public function test_cannot_create_employee_with_duplicate_id_or_email(): void
    {
        Employee::factory()->create([
            'employee_id' => 'EMP-1001',
            'email' => 'existing@company.com',
        ]);

        $response = $this->actingAs($this->admin)->post('/admin/employees', [
            'employee_id' => 'EMP-1001',
            'name' => 'Duplicate ID User',
            'email' => 'unique@company.com',
            'department' => 'IT',
            'designation' => 'Analyst',
            'status' => 'active',
            'joining_date' => '2024-02-01',
        ]);

        $response->assertSessionHasErrors('employee_id');

        $response = $this->actingAs($this->admin)->post('/admin/employees', [
            'employee_id' => 'EMP-1002',
            'name' => 'Duplicate Email User',
            'email' => 'existing@company.com',
            'department' => 'IT',
            'designation' => 'Analyst',
            'status' => 'active',
            'joining_date' => '2024-02-01',
        ]);

        $response->assertSessionHasErrors('email');
    }

    public function test_super_admin_can_view_employee_details(): void
    {
        $employee = Employee::factory()->create([
            'employee_id' => 'EMP-5001',
            'name' => 'Robert Taylor',
            'email' => 'robert@company.com',
            'department' => 'Cybersecurity',
            'designation' => 'Security Architect',
        ]);

        $response = $this->actingAs($this->admin)->get(route('admin.employees.show', $employee));

        $response->assertStatus(200);
        $response->assertSee('Robert Taylor');
        $response->assertSee('EMP-5001');
        $response->assertSee('Cybersecurity');
        $response->assertSee('Security Architect');
    }

    public function test_super_admin_can_view_edit_employee_page(): void
    {
        $employee = Employee::factory()->create();

        $response = $this->actingAs($this->admin)->get(route('admin.employees.edit', $employee));

        $response->assertStatus(200);
        $response->assertSee('Edit Employee Details');
        $response->assertSee($employee->name);
    }

    public function test_super_admin_can_update_employee_details(): void
    {
        $employee = Employee::factory()->create([
            'employee_id' => 'EMP-2001',
            'name' => 'Original Name',
            'email' => 'original@company.com',
            'department' => 'Finance',
            'designation' => 'Accountant',
            'status' => 'active',
            'joining_date' => '2023-05-10',
        ]);

        $updatedData = [
            'employee_id' => 'EMP-2001', // Keeps own ID
            'name' => 'Updated Name',
            'email' => 'original@company.com', // Keeps own Email
            'department' => 'Senior Finance',
            'designation' => 'Financial Controller',
            'contact_number' => '+1 555-9988',
            'status' => 'active',
            'joining_date' => '2023-05-10',
        ];

        $response = $this->actingAs($this->admin)->put(route('admin.employees.update', $employee), $updatedData);

        $response->assertRedirect(route('admin.employees.show', $employee));
        $this->assertDatabaseHas('employees', [
            'id' => $employee->id,
            'name' => 'Updated Name',
            'department' => 'Senior Finance',
            'designation' => 'Financial Controller',
        ]);
    }

    public function test_cannot_update_employee_to_another_employees_duplicate_id_or_email(): void
    {
        $otherEmployee = Employee::factory()->create([
            'employee_id' => 'EMP-TAKEN',
            'email' => 'taken@company.com',
        ]);

        $employee = Employee::factory()->create([
            'employee_id' => 'EMP-MINE',
            'email' => 'mine@company.com',
        ]);

        $response = $this->actingAs($this->admin)->put(route('admin.employees.update', $employee), [
            'employee_id' => 'EMP-TAKEN',
            'name' => 'Attempt Duplicate',
            'email' => 'mine@company.com',
            'department' => 'HR',
            'designation' => 'Generalist',
            'status' => 'active',
            'joining_date' => '2024-01-01',
        ]);

        $response->assertSessionHasErrors('employee_id');

        $response = $this->actingAs($this->admin)->put(route('admin.employees.update', $employee), [
            'employee_id' => 'EMP-MINE',
            'name' => 'Attempt Duplicate',
            'email' => 'taken@company.com',
            'department' => 'HR',
            'designation' => 'Generalist',
            'status' => 'active',
            'joining_date' => '2024-01-01',
        ]);

        $response->assertSessionHasErrors('email');
    }

    public function test_super_admin_can_toggle_employee_active_inactive_status(): void
    {
        $employee = Employee::factory()->create([
            'status' => 'active',
        ]);

        $response = $this->actingAs($this->admin)->patch(route('admin.employees.toggle-status', $employee));

        $response->assertRedirect();
        $this->assertDatabaseHas('employees', [
            'id' => $employee->id,
            'status' => 'inactive',
        ]);

        // Toggle back to active
        $response = $this->actingAs($this->admin)->patch(route('admin.employees.toggle-status', $employee));
        $response->assertRedirect();
        $this->assertDatabaseHas('employees', [
            'id' => $employee->id,
            'status' => 'active',
        ]);
    }

    public function test_super_admin_can_search_employees(): void
    {
        Employee::factory()->create([
            'name' => 'Alice Wonder',
            'email' => 'alice.wonder@test.com',
            'employee_id' => 'EMP-SEARCH-1',
            'department' => 'R&D',
        ]);

        Employee::factory()->create([
            'name' => 'Bob Marley',
            'email' => 'bob.marley@test.com',
            'employee_id' => 'EMP-SEARCH-2',
            'department' => 'Music Operations',
        ]);

        $response = $this->actingAs($this->admin)->get('/admin/employees?search=Wonder');
        $response->assertStatus(200);
        $response->assertSee('Alice Wonder');
        $response->assertDontSee('Bob Marley');

        $response = $this->actingAs($this->admin)->get('/admin/employees?search=EMP-SEARCH-2');
        $response->assertStatus(200);
        $response->assertSee('Bob Marley');
        $response->assertDontSee('Alice Wonder');
    }

    public function test_super_admin_can_filter_employees_by_status(): void
    {
        Employee::factory()->create([
            'name' => 'Active Worker',
            'status' => 'active',
        ]);

        Employee::factory()->create([
            'name' => 'Inactive Worker',
            'status' => 'inactive',
        ]);

        $activeResponse = $this->actingAs($this->admin)->get('/admin/employees?status=active');
        $activeResponse->assertStatus(200);
        $activeResponse->assertSee('Active Worker');
        $activeResponse->assertDontSee('Inactive Worker');

        $inactiveResponse = $this->actingAs($this->admin)->get('/admin/employees?status=inactive');
        $inactiveResponse->assertStatus(200);
        $inactiveResponse->assertSee('Inactive Worker');
        $inactiveResponse->assertDontSee('Active Worker');
    }

    public function test_employee_pagination_works(): void
    {
        Employee::factory()->count(15)->create();

        $response = $this->actingAs($this->admin)->get('/admin/employees');

        $response->assertStatus(200);
        $this->assertEquals(10, $response->viewData('employees')->count());
        $this->assertEquals(15, $response->viewData('employees')->total());
    }

    public function test_dashboard_displays_actual_employee_count(): void
    {
        Employee::factory()->count(3)->create();

        $response = $this->actingAs($this->admin)->get('/admin/dashboard');

        $response->assertStatus(200);
        $response->assertSee('3');
    }

    public function test_super_admin_can_delete_unassigned_employee_and_logs_audit(): void
    {
        $employee = Employee::factory()->create([
            'employee_id' => 'EMP-DEL-01',
            'name' => 'Delete Target',
            'email' => 'delete.target@example.com',
        ]);

        // Delete button visible on index and show pages
        $this->actingAs($this->admin)->get(route('admin.employees.index'))
            ->assertOk()
            ->assertSee('Delete');
        $this->actingAs($this->admin)->get(route('admin.employees.show', $employee))
            ->assertOk()
            ->assertSee('Delete Employee');

        $response = $this->actingAs($this->admin)
            ->delete(route('admin.employees.destroy', $employee));

        $response->assertRedirect(route('admin.employees.index'))
            ->assertSessionHas('status');

        $this->assertDatabaseMissing('employees', [
            'id' => $employee->id,
        ]);

        $audit = AuditLog::where('action', 'employee.delete')->first();
        $this->assertNotNull($audit);
        $this->assertSame('Employee deleted', $audit->action_label);
        $this->assertSame('EMP-DEL-01', $audit->meta['employee_id'] ?? null);
    }

    public function test_cannot_delete_employee_with_assigned_active_device(): void
    {
        $employee = Employee::factory()->create();
        $device = Device::factory()->enrolled()->create([
            'employee_id' => $employee->id,
        ]);

        $response = $this->actingAs($this->admin)
            ->delete(route('admin.employees.destroy', $employee));

        $response->assertRedirect()
            ->assertSessionHas('error', 'Reassign or revoke devices first.');

        $this->assertDatabaseHas('employees', [
            'id' => $employee->id,
        ]);

        // Once the device is revoked, employee deletion succeeds
        $device->update(['status' => 'revoked', 'hardware_uuid' => null]);

        $this->actingAs($this->admin)
            ->delete(route('admin.employees.destroy', $employee))
            ->assertRedirect(route('admin.employees.index'))
            ->assertSessionHas('status');

        $this->assertDatabaseMissing('employees', ['id' => $employee->id]);
    }
}
