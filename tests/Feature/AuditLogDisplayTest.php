<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Device;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AuditLogDisplayTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create([
            'name' => 'Jane Super Admin',
            'email' => 'jane@devicemonitoring.local',
            'role' => 'super_admin',
        ]);
    }

    public function test_action_label_maps_known_codes_and_headlines_unknown(): void
    {
        foreach (AuditLog::ACTION_LABELS as $code => $expectedLabel) {
            $log = new AuditLog(['action' => $code]);
            $this->assertSame($expectedLabel, $log->action_label);
        }

        $unknown = new AuditLog(['action' => 'custom_security_event']);
        $this->assertSame('Custom Security Event', $unknown->action_label);
    }

    public function test_target_label_resolves_models_and_falls_back_when_deleted(): void
    {
        $employee = Employee::factory()->create([
            'name' => 'Alice Dev',
            'employee_id' => 'EMP-002',
        ]);

        $device = Device::factory()->create([
            'name' => 'Laptop-01',
            'device_uid' => 'DEV-ABCD1234',
        ]);

        $empLog = AuditLog::create([
            'user_id' => $this->admin->id,
            'action' => 'employee_status_toggled',
            'target_type' => Employee::class,
            'target_id' => $employee->id,
            'meta' => ['new_status' => 'inactive', 'employee_id' => 'EMP-002'],
            'created_at' => now(),
        ]);

        $devLog = AuditLog::create([
            'user_id' => $this->admin->id,
            'action' => 'device_provisioned',
            'target_type' => Device::class,
            'target_id' => $device->id,
            'created_at' => now(),
        ]);

        $userLog = AuditLog::create([
            'user_id' => $this->admin->id,
            'action' => 'admin_login',
            'target_type' => User::class,
            'target_id' => $this->admin->id,
            'created_at' => now(),
        ]);

        $missingLog = AuditLog::create([
            'user_id' => $this->admin->id,
            'action' => 'employee_updated',
            'target_type' => Employee::class,
            'target_id' => 99999,
            'created_at' => now(),
        ]);

        AuditLog::preloadTargets(collect([$empLog, $devLog, $userLog, $missingLog]));

        $this->assertSame('Alice Dev (EMP-002)', $empLog->target_label);
        $this->assertSame('Laptop-01 (DEV-ABCD1234)', $devLog->target_label);
        $this->assertSame('Jane Super Admin (jane@devicemonitoring.local)', $userLog->target_label);
        $this->assertSame('Employee #99999', $missingLog->target_label);
    }

    public function test_audit_logs_page_renders_human_readable_data_and_filters(): void
    {
        $employee = Employee::factory()->create([
            'name' => 'Bob Engineer',
            'employee_id' => '002',
        ]);

        $device = Device::factory()->create([
            'name' => 'Dell Latitude',
            'device_uid' => 'DEV-XYZ999',
        ]);

        AuditLog::create([
            'user_id' => $this->admin->id,
            'action' => 'employee_status_toggled',
            'target_type' => Employee::class,
            'target_id' => $employee->id,
            'ip_address' => '127.0.0.1',
            'meta' => ['new_status' => 'inactive', 'employee_id' => '002'],
            'created_at' => now(),
        ]);

        AuditLog::create([
            'user_id' => $this->admin->id,
            'action' => 'device_revoked',
            'target_type' => Device::class,
            'target_id' => $device->id,
            'ip_address' => '127.0.0.1',
            'meta' => ['device_uid' => 'DEV-XYZ999', 'name' => 'Dell Latitude'],
            'created_at' => now()->subMinute(),
        ]);

        DB::enableQueryLog();
        $response = $this->actingAs($this->admin)->get(route('admin.audit-logs.index'));
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $response->assertOk();
        $response->assertDontSee('Immutable governance and security activity log.');
        $response->assertSee('Employee status changed');
        $response->assertSee('Device access revoked');
        $response->assertSee('Bob Engineer (002)');
        $response->assertSee('Dell Latitude (DEV-XYZ999)');
        $response->assertSee('New status:');
        $response->assertSee('Inactive');
        $response->assertDontSee('{"new_status":"inactive"');

        // Preloading ensures bounded query count (auth/users/audit_logs/count + 1 query per target model type)
        $this->assertLessThanOrEqual(8, count($queries));

        // Action dropdown filters by raw code
        $filtered = $this->actingAs($this->admin)->get(route('admin.audit-logs.index', [
            'action' => 'employee_status_toggled',
        ]));

        $filtered->assertOk();
        $filtered->assertSee('Bob Engineer (002)');
        $filtered->assertDontSee('Dell Latitude (DEV-XYZ999)');
    }

    public function test_audit_logs_csv_exports_readable_action_and_target(): void
    {
        $employee = Employee::factory()->create([
            'name' => 'Clara Ops',
            'employee_id' => 'EMP-077',
        ]);

        AuditLog::create([
            'user_id' => $this->admin->id,
            'action' => 'employee_status_toggled',
            'target_type' => Employee::class,
            'target_id' => $employee->id,
            'ip_address' => '10.0.0.5',
            'meta' => ['new_status' => 'active', 'employee_id' => 'EMP-077'],
            'created_at' => now(),
        ]);

        $response = $this->actingAs($this->admin)->get(route('admin.audit-logs.index', ['export' => 'csv']));
        $response->assertOk();

        $csv = $response->streamedContent();
        $this->assertStringContainsString('Employee status changed', $csv);
        $this->assertStringContainsString('Clara Ops (EMP-077)', $csv);
        $this->assertStringContainsString('New status: Active', $csv);
    }
}
