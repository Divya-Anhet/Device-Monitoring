<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\DeviceAssignment;
use App\Models\DeviceInstalledApplication;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeviceManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Employee $employeeA;
    private Employee $employeeB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create([
            'role' => 'super_admin',
        ]);

        $this->employeeA = Employee::factory()->create([
            'name' => 'Alex Rivera',
            'email' => 'alex.rivera@example.com',
            'employee_id' => 'EMP-DEV-MGMT-A',
            'status' => 'active',
        ]);

        $this->employeeB = Employee::factory()->create([
            'name' => 'Jordan Casey',
            'email' => 'jordan.casey@example.com',
            'employee_id' => 'EMP-DEV-MGMT-B',
            'status' => 'active',
        ]);
    }

    public function test_super_admin_can_view_device_listing_with_accurate_counts(): void
    {
        Device::factory()->create([
            'name' => 'Dev-Machine-Alpha',
            'employee_id' => $this->employeeA->id,
            'platform' => 'windows',
            'status' => 'pending',
        ]);

        Device::factory()->enrolled()->create([
            'name' => 'Dev-Machine-Beta',
            'employee_id' => $this->employeeB->id,
            'platform' => 'android',
        ]);

        $response = $this->actingAs($this->admin)->get('/admin/devices');

        $response->assertStatus(200);
        $response->assertSee('Device Inventory');
        $response->assertSee('Dev-Machine-Alpha');
        $response->assertSee('Dev-Machine-Beta');
        $response->assertSee('Alex Rivera');
        $response->assertSee('Jordan Casey');
    }

    public function test_initial_device_provisioning_creates_initial_assignment_history(): void
    {
        $response = $this->actingAs($this->admin)->post('/admin/devices', [
            'employee_id' => $this->employeeA->id,
            'name' => 'Workstation-Initial',
            'asset_code' => 'AST-INITIAL',
            'platform' => 'windows',
            'zone' => 'Chennai',
            'location' => 'Head Office',
        ]);

        $response->assertRedirect();

        $device = Device::where('name', 'Workstation-Initial')->first();
        $this->assertNotNull($device);

        $this->assertDatabaseHas('device_assignments', [
            'device_id' => $device->id,
            'employee_id' => $this->employeeA->id,
            'previous_employee_id' => null,
            'assigned_by' => $this->admin->id,
        ]);

        $this->assertCount(1, $device->assignments);
        $this->assertNull($device->assignments->first()->ended_at);
    }

    public function test_super_admin_can_reassign_device_to_another_employee(): void
    {
        $device = Device::factory()->create([
            'employee_id' => $this->employeeA->id,
            'status' => 'enrolled',
        ]);

        // Create initial assignment
        $initialAssignment = DeviceAssignment::factory()->create([
            'device_id' => $device->id,
            'employee_id' => $this->employeeA->id,
            'previous_employee_id' => null,
            'assigned_by' => $this->admin->id,
            'assigned_at' => now()->subMonths(3),
            'ended_at' => null,
        ]);

        $response = $this->actingAs($this->admin)->post("/admin/devices/{$device->id}/reassign", [
            'employee_id' => $this->employeeB->id,
            'notes' => 'Employee transferred to operations department.',
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('status');

        $device->refresh();
        $initialAssignment->refresh();

        // Device should point to new employee
        $this->assertEquals($this->employeeB->id, $device->employee_id);

        // Initial assignment should have ended
        $this->assertNotNull($initialAssignment->ended_at);

        // New assignment record should be logged
        $this->assertDatabaseHas('device_assignments', [
            'device_id' => $device->id,
            'employee_id' => $this->employeeB->id,
            'previous_employee_id' => $this->employeeA->id,
            'assigned_by' => $this->admin->id,
            'ended_at' => null,
            'notes' => 'Employee transferred to operations department.',
        ]);

        $this->assertCount(2, $device->assignments);
    }

    public function test_reassignment_fails_if_selecting_same_employee(): void
    {
        $device = Device::factory()->create([
            'employee_id' => $this->employeeA->id,
        ]);

        $response = $this->actingAs($this->admin)->post("/admin/devices/{$device->id}/reassign", [
            'employee_id' => $this->employeeA->id, // Same employee
        ]);

        $response->assertSessionHasErrors('employee_id');
    }

    public function test_reassignment_fails_if_employee_is_inactive(): void
    {
        $inactiveEmployee = Employee::factory()->inactive()->create();

        $device = Device::factory()->create([
            'employee_id' => $this->employeeA->id,
        ]);

        $response = $this->actingAs($this->admin)->post("/admin/devices/{$device->id}/reassign", [
            'employee_id' => $inactiveEmployee->id,
        ]);

        $response->assertSessionHasErrors('employee_id');
    }

    public function test_reassignment_fails_if_device_is_revoked(): void
    {
        $device = Device::factory()->revoked()->create([
            'employee_id' => $this->employeeA->id,
        ]);

        $response = $this->actingAs($this->admin)->post("/admin/devices/{$device->id}/reassign", [
            'employee_id' => $this->employeeB->id,
        ]);

        $response->assertSessionHas('error');
    }

    public function test_device_details_displays_assignment_history(): void
    {
        $device = Device::factory()->create([
            'employee_id' => $this->employeeB->id,
        ]);

        DeviceAssignment::factory()->create([
            'device_id' => $device->id,
            'employee_id' => $this->employeeA->id,
            'previous_employee_id' => null,
            'assigned_at' => now()->subDays(60),
            'ended_at' => now()->subDays(10),
            'notes' => 'Initial deployment note',
        ]);

        DeviceAssignment::factory()->create([
            'device_id' => $device->id,
            'employee_id' => $this->employeeB->id,
            'previous_employee_id' => $this->employeeA->id,
            'assigned_at' => now()->subDays(10),
            'ended_at' => null,
            'notes' => 'Reassigned deployment note',
        ]);

        $response = $this->actingAs($this->admin)->get("/admin/devices/{$device->id}");

        $response->assertStatus(200);
        $response->assertSee('Device Assignment History');
        $response->assertSee('Initial deployment note');
        $response->assertSee('Reassigned deployment note');
        $response->assertSee('Alex Rivera');
        $response->assertSee('Jordan Casey');
    }

    public function test_device_details_handles_telemetry_availability(): void
    {
        // 1. Device without hardware telemetry
        $deviceWithoutTelemetry = Device::factory()->enrolled()->create([
            'battery_level' => null,
            'ram_total' => null,
            'storage_total' => null,
        ]);

        $responseEmpty = $this->actingAs($this->admin)->get("/admin/devices/{$deviceWithoutTelemetry->id}");
        $responseEmpty->assertStatus(200);
        $responseEmpty->assertSee('Not reported');
        $responseEmpty->assertSee('Awaiting agent hardware telemetry');

        // 2. Device with hardware telemetry
        $deviceWithTelemetry = Device::factory()->enrolled()->create([
            'model' => 'Precision 5570',
            'battery_level' => 88,
            'battery_status' => 'AC Power',
            'ram_total' => '32 GB',
            'ram_used' => '14.2 GB',
            'storage_total' => '1 TB',
            'storage_used' => '340 GB',
        ]);

        $responseTelemetry = $this->actingAs($this->admin)->get("/admin/devices/{$deviceWithTelemetry->id}");
        $responseTelemetry->assertStatus(200);
        $responseTelemetry->assertSee('Precision 5570');
        $responseTelemetry->assertSee('88%');
        $responseTelemetry->assertSee('32 GB');
        $responseTelemetry->assertSee('14.2 GB');
        $responseTelemetry->assertSee('1 TB');
    }

    public function test_device_agent_can_sync_hardware_telemetry_via_heartbeat(): void
    {
        $rawBearerToken = 'dvt_telemetry_token_12345';

        $device = Device::factory()->enrolled()->create([
            'api_token_hash' => hash('sha256', $rawBearerToken),
        ]);

        $response = $this->withHeader('Authorization', 'Bearer ' . $rawBearerToken)
            ->postJson('/api/v1/devices/heartbeat', [
                'model' => 'ThinkStation P360',
                'battery_level' => 100,
                'battery_status' => 'Full',
                'ram_total' => '64 GB',
                'ram_used' => '18.5 GB',
                'storage_total' => '2 TB',
                'storage_used' => '420 GB',
            ]);

        $response->assertStatus(200);
        $response->assertJson(['status' => 'acknowledged']);

        $device->refresh();
        $this->assertEquals('ThinkStation P360', $device->model);
        $this->assertEquals(100, $device->battery_level);
        $this->assertEquals('Full', $device->battery_status);
        $this->assertEquals('64 GB', $device->ram_total);
        $this->assertEquals('18.5 GB', $device->ram_used);
        $this->assertEquals('2 TB', $device->storage_total);
        $this->assertEquals('420 GB', $device->storage_used);
    }

    public function test_device_agent_can_sync_installed_applications_inventory(): void
    {
        $rawBearerToken = 'dvt_app_sync_token_998877';

        $device = Device::factory()->enrolled()->create([
            'api_token_hash' => hash('sha256', $rawBearerToken),
        ]);

        $applicationsPayload = [
            'applications' => [
                [
                    'name' => 'Corporate VPN Client',
                    'version' => '5.2.1',
                    'publisher' => 'SecureNet Systems',
                    'installed_at' => '2024-01-15',
                    'size' => '45 MB',
                ],
                [
                    'name' => 'Antivirus Protection Agent',
                    'version' => '12.0.4',
                    'publisher' => 'CyberGuard Security',
                    'installed_at' => '2024-02-01',
                    'size' => '120 MB',
                ],
            ],
        ];

        $response = $this->withHeader('Authorization', 'Bearer ' . $rawBearerToken)
            ->postJson('/api/v1/devices/applications', $applicationsPayload);

        $response->assertStatus(200);
        $response->assertJson([
            'message' => 'Applications successfully synchronized.',
            'total_installed' => 2,
        ]);

        $this->assertDatabaseHas('device_installed_applications', [
            'device_id' => $device->id,
            'name' => 'Corporate VPN Client',
            'version' => '5.2.1',
        ]);

        $this->assertDatabaseHas('device_installed_applications', [
            'device_id' => $device->id,
            'name' => 'Antivirus Protection Agent',
            'version' => '12.0.4',
        ]);

        $this->assertCount(2, $device->installedApplications);
    }

    public function test_android_inventory_replaces_the_previous_snapshot_across_batches(): void
    {
        $token = 'dvt_android_inventory_test';
        $device = Device::factory()->enrolled()->create([
            'platform' => 'android',
            'api_token_hash' => hash('sha256', $token),
        ]);
        DeviceInstalledApplication::factory()->create(['device_id' => $device->id, 'name' => 'Old app']);

        $apps = array_map(fn ($number) => [
            'name' => "Android app $number",
            'publisher' => "com.example.app$number",
            'installed_at' => '2026-12-01',
        ], range(1, 205));

        $this->withToken($token)->postJson('/api/v1/devices/applications', ['applications' => $apps])
            ->assertOk()->assertJsonPath('total_installed', 205);

        $this->assertSame(205, $device->installedApplications()->count());
        $this->assertDatabaseMissing('device_installed_applications', ['device_id' => $device->id, 'name' => 'Old app']);
        $this->assertDatabaseHas('device_installed_applications', ['device_id' => $device->id, 'publisher' => 'com.example.app205']);
    }

    public function test_device_details_displays_installed_applications_list(): void
    {
        $device = Device::factory()->enrolled()->create(['employee_id' => $this->employeeA->id]);

        DeviceInstalledApplication::factory()->create([
            'device_id' => $device->id,
            'name' => 'Endpoint Telemetry Service',
            'version' => '1.0.8',
            'publisher' => 'Corporate IT',
        ]);

        $response = $this->actingAs($this->admin)->get("/admin/devices/{$device->id}");

        $response->assertStatus(200);
        $response->assertSee('Installed Applications Inventory');
        $response->assertSee('Endpoint Telemetry Service');
        $response->assertSee('1.0.8');
        $response->assertSee('Corporate IT');
    }

    public function test_connectivity_status_evaluates_threshold(): void
    {
        $offlineSeconds = (int) config('monitoring.offline_after_seconds', 60);

        // Enrolled and pinged within threshold -> Online
        $onlineDevice = Device::factory()->enrolled()->create([
            'platform' => 'windows',
            'last_seen_at' => now()->subSeconds($offlineSeconds / 2),
        ]);
        $this->assertTrue($onlineDevice->isOnline());

        // Enrolled and pinged beyond threshold -> Offline
        $offlineDevice = Device::factory()->enrolled()->create([
            'platform' => 'windows',
            'last_seen_at' => now()->subSeconds($offlineSeconds + 10),
        ]);
        $this->assertFalse($offlineDevice->isOnline());

        // Pending device never enrolled -> Not online
        $pendingDevice = Device::factory()->create([
            'status' => 'pending',
            'last_seen_at' => now()->subSeconds(10),
        ]);
        $this->assertFalse($pendingDevice->isOnline());

        // Revoked device -> Not online
        $revokedDevice = Device::factory()->revoked()->create([
            'last_seen_at' => now()->subSeconds(10),
        ]);
        $this->assertFalse($revokedDevice->isOnline());
    }
}
