<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class DeviceEnrollmentTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create([
            'role' => 'super_admin',
        ]);

        $this->employee = Employee::factory()->create([
            'name' => 'Taylor Reed',
            'email' => 'taylor.reed@example.com',
            'employee_id' => 'EMP-7701',
        ]);
    }

    public function test_unauthenticated_user_cannot_access_admin_device_routes(): void
    {
        $response = $this->get('/admin/devices');
        $response->assertRedirect('/admin/login');

        $response = $this->get('/admin/devices/create');
        $response->assertRedirect('/admin/login');
    }

    public function test_non_admin_user_cannot_access_admin_device_routes(): void
    {
        $employeeUser = User::factory()->create([
            'role' => 'employee',
        ]);

        $response = $this->actingAs($employeeUser)->get('/admin/devices');
        $response->assertForbidden();

        $response = $this->actingAs($employeeUser)->get('/admin/devices/create');
        $response->assertForbidden();
    }

    public function test_super_admin_can_provision_windows_and_android_devices(): void
    {
        // 1. Windows Provisioning
        $winResponse = $this->actingAs($this->admin)->post('/admin/devices', [
            'employee_id' => $this->employee->id,
            'name' => 'Workstation-Win-01',
            'platform' => 'windows',
            'serial_number' => 'WIN-SER-9988',
        ]);

        $winResponse->assertRedirect();
        $this->assertDatabaseHas('devices', [
            'employee_id' => $this->employee->id,
            'name' => 'Workstation-Win-01',
            'platform' => 'windows',
            'status' => 'pending',
            'serial_number' => 'WIN-SER-9988',
        ]);

        $device = Device::where('name', 'Workstation-Win-01')->first();
        $this->assertNotNull($device->enrollment_token_hash);
        $this->assertTrue(session()->has('plain_enrollment_token'));

        // 2. Android Provisioning
        $androidResponse = $this->actingAs($this->admin)->post('/admin/devices', [
            'employee_id' => $this->employee->id,
            'name' => 'Corporate-Pixel-01',
            'platform' => 'android',
        ]);

        $androidResponse->assertRedirect();
        $this->assertDatabaseHas('devices', [
            'name' => 'Corporate-Pixel-01',
            'platform' => 'android',
            'status' => 'pending',
        ]);
    }

    public function test_device_provisioning_validates_platform(): void
    {
        $response = $this->actingAs($this->admin)->post('/admin/devices', [
            'employee_id' => $this->employee->id,
            'name' => 'Invalid Platform Device',
            'platform' => 'ios', // Unsupported
        ]);

        $response->assertSessionHasErrors('platform');
    }

    public function test_successful_client_device_enrollment_handshake(): void
    {
        $plainEnrollmentToken = 'ENROLL-TEST-1234-5678';

        $device = Device::factory()->create([
            'employee_id' => $this->employee->id,
            'platform' => 'windows',
            'status' => 'pending',
            'enrollment_token_hash' => hash('sha256', $plainEnrollmentToken),
            'enrollment_token_expires_at' => now()->addHours(24),
        ]);

        $response = $this->postJson('/api/v1/devices/enroll', [
            'enrollment_token' => $plainEnrollmentToken,
            'hardware_uuid' => 'HW-UUID-4455-6677',
            'platform' => 'windows',
            'os_name' => 'Windows 11 Enterprise',
            'os_version' => '23H2 (Build 22631.3296)',
            'device_name' => 'Engineering-Rig-01',
            'serial_number' => 'SN-WIN-001',
        ]);

        $response->assertStatus(200);
        $response->assertJsonStructure([
            'message',
            'device_uid',
            'name',
            'platform',
            'status',
            'device_token',
            'enrolled_at',
        ]);

        $device->refresh();

        $this->assertEquals('enrolled', $device->status);
        $this->assertEquals('HW-UUID-4455-6677', $device->hardware_uuid);
        $this->assertEquals('Windows 11 Enterprise', $device->os_name);
        $this->assertNull($device->enrollment_token_hash); // Token consumed
        $this->assertNotNull($device->api_token_hash);
        $this->assertNotNull($device->enrolled_at);
        $this->assertNotNull($device->last_seen_at);
    }

    public function test_enrollment_fails_with_invalid_or_expired_token(): void
    {
        // 1. Invalid Token
        $response = $this->postJson('/api/v1/devices/enroll', [
            'enrollment_token' => 'NON-EXISTENT-TOKEN',
            'hardware_uuid' => 'HW-UUID-999',
            'platform' => 'windows',
            'os_name' => 'Windows 11',
            'os_version' => '23H2',
        ]);

        $response->assertStatus(401);

        // 2. Expired Token
        $expiredToken = 'ENROLL-EXPIRED-TOKEN';
        Device::factory()->create([
            'platform' => 'windows',
            'status' => 'pending',
            'enrollment_token_hash' => hash('sha256', $expiredToken),
            'enrollment_token_expires_at' => now()->subHour(),
        ]);

        $responseExpired = $this->postJson('/api/v1/devices/enroll', [
            'enrollment_token' => $expiredToken,
            'hardware_uuid' => 'HW-UUID-888',
            'platform' => 'windows',
            'os_name' => 'Windows 11',
            'os_version' => '23H2',
        ]);

        $responseExpired->assertStatus(401);
    }

    public function test_enrollment_rejects_platform_mismatch(): void
    {
        $plainToken = 'ENROLL-WINDOWS-TOKEN';
        Device::factory()->create([
            'platform' => 'windows',
            'status' => 'pending',
            'enrollment_token_hash' => hash('sha256', $plainToken),
            'enrollment_token_expires_at' => now()->addHours(24),
        ]);

        // Attempting to enroll an Android agent with a Windows token
        $response = $this->postJson('/api/v1/devices/enroll', [
            'enrollment_token' => $plainToken,
            'hardware_uuid' => 'HW-ANDROID-001',
            'platform' => 'android',
            'os_name' => 'Android 14',
            'os_version' => 'API 34',
        ]);

        $response->assertStatus(422);
        $this->assertStringContainsString('Platform mismatch', $response->json('message'));
    }

    public function test_enrollment_rejects_duplicate_hardware_identifier(): void
    {
        $existingHwUuid = 'HARDWARE-IDENTIFIER-ALREADY-ENROLLED';

        // Existing enrolled device
        Device::factory()->enrolled()->create([
            'hardware_uuid' => $existingHwUuid,
        ]);

        // Second device attempting enrollment
        $secondToken = 'ENROLL-SECOND-DEVICE';
        Device::factory()->create([
            'platform' => 'windows',
            'status' => 'pending',
            'enrollment_token_hash' => hash('sha256', $secondToken),
            'enrollment_token_expires_at' => now()->addHours(24),
        ]);

        $response = $this->postJson('/api/v1/devices/enroll', [
            'enrollment_token' => $secondToken,
            'hardware_uuid' => $existingHwUuid,
            'platform' => 'windows',
            'os_name' => 'Windows 11',
            'os_version' => '23H2',
        ]);

        $response->assertStatus(422);
        $this->assertStringContainsString('already enrolled', $response->json('message'));
    }

    public function test_enrolled_device_can_authenticate_heartbeat_telemetry(): void
    {
        $rawBearerToken = 'dvt_secret_bearer_token_1234567890';

        $device = Device::factory()->enrolled()->create([
            'api_token_hash' => hash('sha256', $rawBearerToken),
            'last_seen_at' => now()->subHours(2),
        ]);

        $response = $this->withHeader('Authorization', 'Bearer ' . $rawBearerToken)
            ->postJson('/api/v1/devices/heartbeat');

        $response->assertStatus(200);
        $response->assertJson([
            'status' => 'acknowledged',
            'device_uid' => $device->device_uid,
        ]);

        $device->refresh();
        $this->assertTrue($device->last_seen_at->isAfter(now()->subMinute()));
    }

    public function test_super_admin_can_revoke_device_and_invalidate_tokens(): void
    {
        $rawBearerToken = 'dvt_token_to_be_revoked';

        $device = Device::factory()->enrolled()->create([
            'api_token_hash' => hash('sha256', $rawBearerToken),
        ]);

        $response = $this->actingAs($this->admin)->post("/admin/devices/{$device->id}/revoke");

        $response->assertRedirect();
        $device->refresh();
        $this->assertEquals('revoked', $device->status);
        $this->assertNull($device->api_token_hash);

        // Client agent using old token receives 401 (token invalidated)
        $apiResponse = $this->withHeader('Authorization', 'Bearer ' . $rawBearerToken)
            ->postJson('/api/v1/devices/heartbeat');

        $apiResponse->assertStatus(401);
    }

    public function test_super_admin_can_filter_and_search_devices(): void
    {
        Device::factory()->create([
            'name' => 'Alpha Workstation',
            'device_uid' => 'DEV-ALPHA99',
            'platform' => 'windows',
            'status' => 'enrolled',
        ]);

        Device::factory()->create([
            'name' => 'Beta Mobile',
            'device_uid' => 'DEV-BETA88',
            'platform' => 'android',
            'status' => 'pending',
        ]);

        $searchResponse = $this->actingAs($this->admin)->get('/admin/devices?search=ALPHA99');
        $searchResponse->assertStatus(200);
        $searchResponse->assertSee('Alpha Workstation');
        $searchResponse->assertDontSee('Beta Mobile');

        $platformResponse = $this->actingAs($this->admin)->get('/admin/devices?platform=android');
        $platformResponse->assertStatus(200);
        $platformResponse->assertSee('Beta Mobile');
        $platformResponse->assertDontSee('Alpha Workstation');
    }

    public function test_dashboard_reflects_device_counts_accurately(): void
    {
        $offlineSeconds = (int) config('monitoring.offline_after_seconds', 60);

        // 1 Online (seen within threshold)
        Device::factory()->enrolled()->create([
            'last_seen_at' => now()->subSeconds($offlineSeconds / 2),
        ]);

        // 1 Offline (seen 2 hours ago)
        Device::factory()->enrolled()->create([
            'last_seen_at' => now()->subHours(2),
        ]);

        // 1 Pending
        Device::factory()->create([
            'status' => 'pending',
        ]);

        $response = $this->actingAs($this->admin)->get('/admin/dashboard');

        $response->assertStatus(200);
        $stats = $response->viewData('stats');

        $this->assertEquals(3, $stats['total_devices']);
        $this->assertEquals(1, $stats['online_devices']);
        $this->assertEquals(1, $stats['offline_devices']);
    }
}
