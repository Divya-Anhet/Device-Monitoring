<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeviceResetAndOfflineFlagTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['role' => 'super_admin']);
        $this->employee = Employee::factory()->create(['status' => 'active']);
    }

    public function test_enroll_and_heartbeat_return_offline_grace_lock_enabled_false_by_default(): void
    {
        $enrollToken = 'ENROLL-ABCD-EFGH-IJKL';
        $device = Device::factory()->create([
            'employee_id' => $this->employee->id,
            'platform' => 'windows',
            'status' => 'pending',
            'enrollment_token_hash' => hash('sha256', $enrollToken),
            'enrollment_token_expires_at' => now()->addHours(48),
        ]);

        $enrollRes = $this->postJson(route('api.v1.devices.enroll'), [
            'enrollment_token' => $enrollToken,
            'hardware_uuid' => 'hw-grace-flag-001',
            'platform' => 'windows',
            'os_name' => 'Windows 11',
            'os_version' => '10.0.26100',
        ]);

        $enrollRes->assertOk()
            ->assertJson([
                'offline_grace_lock_enabled' => false,
                'offline_grace_seconds' => 120,
            ]);

        $apiToken = $enrollRes->json('device_token');

        $hbRes = $this->withToken($apiToken)->postJson(route('api.v1.devices.heartbeat'), [
            'locked_state' => false,
        ]);

        $hbRes->assertOk()
            ->assertJson([
                'offline_grace_lock_enabled' => false,
                'offline_grace_seconds' => 120,
            ]);
    }

    public function test_admin_reset_enrollment_flow_and_hardware_uuid_binding(): void
    {
        $oldApiToken = 'dvt_old_token_1234567890';
        $device = Device::factory()->enrolled()->create([
            'employee_id' => $this->employee->id,
            'platform' => 'windows',
            'hardware_uuid' => 'hw-laptop-same-001',
            'api_token_hash' => hash('sha256', $oldApiToken),
            'device_secret' => 'old_secret_value',
        ]);

        // Non-admin / guest cannot call reset-enrollment
        $this->post(route('admin.devices.reset-enrollment', $device))
            ->assertRedirect(route('admin.login'));

        $nonAdmin = User::factory()->create(['role' => 'employee']);
        $this->actingAs($nonAdmin)
            ->post(route('admin.devices.reset-enrollment', $device))
            ->assertStatus(403);

        // Admin calls reset-enrollment
        $resetRes = $this->actingAs($this->admin)
            ->post(route('admin.devices.reset-enrollment', $device));

        $resetRes->assertRedirect(route('admin.devices.show', $device));
        $resetRes->assertSessionHas('plain_enrollment_token');
        $newEnrollToken = session('plain_enrollment_token');
        $this->assertStringStartsWith('ENROLL-', $newEnrollToken);

        $device->refresh();
        $this->assertSame('pending', $device->status);
        $this->assertNull($device->api_token_hash);
        $this->assertNull($device->device_secret);
        $this->assertSame('hw-laptop-same-001', $device->hardware_uuid);
        $this->assertNotNull($device->enrollment_token_expires_at);
        $this->assertTrue($device->enrollment_token_expires_at->isAfter(now()->addHours(47)));

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'device_enrollment_reset',
            'target_id' => $device->id,
        ]);

        // Old API token immediately gets 401
        $this->withToken($oldApiToken)
            ->postJson(route('api.v1.devices.heartbeat'), ['locked_state' => false])
            ->assertStatus(401);

        // Different hardware_uuid is rejected with 422
        $this->postJson(route('api.v1.devices.enroll'), [
            'enrollment_token' => $newEnrollToken,
            'hardware_uuid' => 'hw-other-laptop-999',
            'platform' => 'windows',
            'os_name' => 'Windows 11',
            'os_version' => '10.0.26100',
        ])->assertStatus(422)
            ->assertJsonFragment(['message' => 'Hardware UUID mismatch. This reset enrollment token is bound to a different device.']);

        // Same hardware_uuid succeeds and issues fresh credentials
        $reEnrollRes = $this->postJson(route('api.v1.devices.enroll'), [
            'enrollment_token' => $newEnrollToken,
            'hardware_uuid' => 'hw-laptop-same-001',
            'platform' => 'windows',
            'os_name' => 'Windows 11',
            'os_version' => '10.0.26100',
        ]);

        $reEnrollRes->assertOk()
            ->assertJsonStructure(['device_token', 'device_secret']);
        $this->assertNotSame($oldApiToken, $reEnrollRes->json('device_token'));
    }

    public function test_reset_enrollment_respects_48h_expiry(): void
    {
        $device = Device::factory()->enrolled()->create([
            'employee_id' => $this->employee->id,
            'platform' => 'windows',
            'hardware_uuid' => 'hw-expiry-001',
        ]);

        $this->actingAs($this->admin)
            ->post(route('admin.devices.reset-enrollment', $device));

        $token = session('plain_enrollment_token');
        $device->update(['enrollment_token_expires_at' => now()->subMinute()]);

        $this->postJson(route('api.v1.devices.enroll'), [
            'enrollment_token' => $token,
            'hardware_uuid' => 'hw-expiry-001',
            'platform' => 'windows',
            'os_name' => 'Windows 11',
            'os_version' => '10.0.26100',
        ])->assertStatus(401);
    }

    public function test_long_offline_indicator_displays_on_devices_index_and_show(): void
    {
        $longOfflineDevice = Device::factory()->enrolled()->create([
            'employee_id' => $this->employee->id,
            'name' => 'Stale-Laptop-01',
            'platform' => 'windows',
            'last_seen_at' => now()->subHours(25),
        ]);

        $recentOfflineDevice = Device::factory()->enrolled()->create([
            'employee_id' => $this->employee->id,
            'name' => 'Recent-Laptop-02',
            'platform' => 'windows',
            'last_seen_at' => now()->subHours(2),
        ]);

        $this->assertTrue($longOfflineDevice->isLongOffline());
        $this->assertFalse($recentOfflineDevice->isLongOffline());

        $this->actingAs($this->admin)
            ->get(route('admin.devices.index'))
            ->assertOk()
            ->assertSee('Offline over 24h (check device)');

        $this->actingAs($this->admin)
            ->get(route('admin.devices.show', $longOfflineDevice))
            ->assertOk()
            ->assertSee('Offline over 24h (check device)');
    }
}
