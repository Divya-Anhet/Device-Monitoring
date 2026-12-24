<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\DeviceStatusLog;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PDOException;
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
            'asset_code' => 'AST-WIN-01',
            'platform' => 'windows',
            'zone' => 'Chennai',
            'location' => 'Head Office',
        ]);

        $winResponse->assertRedirect();
        $this->assertDatabaseHas('devices', [
            'employee_id' => $this->employee->id,
            'name' => 'Workstation-Win-01',
            'asset_code' => 'AST-WIN-01',
            'platform' => 'windows',
            'status' => 'pending',
            'serial_number' => null,
        ]);

        $device = Device::where('name', 'Workstation-Win-01')->first();
        $this->assertNotNull($device->enrollment_token_hash);
        $this->assertTrue(session()->has('plain_enrollment_token'));

        // 2. Android Provisioning
        $androidResponse = $this->actingAs($this->admin)->post('/admin/devices', [
            'employee_id' => $this->employee->id,
            'name' => 'Corporate-Pixel-01',
            'asset_code' => 'AST-PIXEL-01',
            'platform' => 'android',
            'zone' => 'Bengaluru',
            'location' => 'Whitefield Branch',
        ]);

        $androidResponse->assertRedirect();
        $this->assertDatabaseHas('devices', [
            'name' => 'Corporate-Pixel-01',
            'asset_code' => 'AST-PIXEL-01',
            'platform' => 'android',
            'status' => 'pending',
        ]);
    }

    public function test_device_provisioning_validates_platform(): void
    {
        $response = $this->actingAs($this->admin)->post('/admin/devices', [
            'employee_id' => $this->employee->id,
            'name' => 'Invalid Platform Device',
            'asset_code' => 'AST-INVALID-PLATFORM',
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
        $response->assertJson([
            'message' => 'This device is already enrolled. Revoke the existing record first.',
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'device_enrollment_conflict',
            'target_type' => Device::class,
        ]);
    }

    public function test_device_can_re_enroll_after_previous_device_was_revoked(): void
    {
        $hardwareUuid = 'HW-UUID-REENROLL-001';

        // 1. Legacy revoked record still holding hardware_uuid and history
        $revokedDevice = Device::factory()->revoked()->create([
            'employee_id' => $this->employee->id,
            'hardware_uuid' => $hardwareUuid,
            'device_uid' => 'DEV-REVOKED-OLD',
        ]);

        DeviceStatusLog::create([
            'device_id' => $revokedDevice->id,
            'status' => 'offline',
            'changed_at' => now()->subDay(),
        ]);

        // Re-enroll new pending record with the same hardware_uuid
        $newToken = 'ENROLL-REENROLL-TOKEN-01';
        $newDevice = Device::factory()->create([
            'employee_id' => $this->employee->id,
            'platform' => 'windows',
            'status' => 'pending',
            'enrollment_token_hash' => hash('sha256', $newToken),
            'enrollment_token_expires_at' => now()->addHours(24),
        ]);

        $response = $this->postJson('/api/v1/devices/enroll', [
            'enrollment_token' => $newToken,
            'hardware_uuid' => $hardwareUuid,
            'platform' => 'windows',
            'os_name' => 'Windows 11 Pro',
            'os_version' => '24H2',
        ]);

        $response->assertStatus(200)
            ->assertJson([
                'status' => 'enrolled',
                'device_uid' => $newDevice->device_uid,
            ]);

        $revokedDevice->refresh();
        $newDevice->refresh();

        $this->assertEquals('revoked', $revokedDevice->status);
        $this->assertNull($revokedDevice->hardware_uuid);
        $this->assertDatabaseHas('device_status_logs', [
            'device_id' => $revokedDevice->id,
            'status' => 'offline',
        ]);

        $this->assertEquals('enrolled', $newDevice->status);
        $this->assertEquals($hardwareUuid, $newDevice->hardware_uuid);

        // 2. Revoking the newly enrolled device clears hardware_uuid immediately so another re-enroll works cleanly
        $this->actingAs($this->admin)
            ->post("/admin/devices/{$newDevice->id}/revoke")
            ->assertRedirect();

        $newDevice->refresh();
        $this->assertEquals('revoked', $newDevice->status);
        $this->assertNull($newDevice->hardware_uuid);
        $this->assertNull($newDevice->api_token_hash);

        $thirdToken = 'ENROLL-REENROLL-TOKEN-02';
        $thirdDevice = Device::factory()->create([
            'employee_id' => $this->employee->id,
            'platform' => 'windows',
            'status' => 'pending',
            'enrollment_token_hash' => hash('sha256', $thirdToken),
            'enrollment_token_expires_at' => now()->addHours(24),
        ]);

        $thirdResponse = $this->postJson('/api/v1/devices/enroll', [
            'enrollment_token' => $thirdToken,
            'hardware_uuid' => $hardwareUuid,
            'platform' => 'windows',
            'os_name' => 'Windows 11 Pro',
            'os_version' => '24H2',
        ]);

        $thirdResponse->assertStatus(200);
        $this->assertEquals($hardwareUuid, $thirdDevice->fresh()->hardware_uuid);
    }

    public function test_enrollment_returns_422_on_unique_constraint_race_condition_and_keeps_unique_index(): void
    {
        $this->assertTrue(Schema::hasIndex('devices', ['hardware_uuid'], 'unique'));

        $plainToken = 'ENROLL-RACE-COND-001';
        $device = Device::factory()->create([
            'employee_id' => $this->employee->id,
            'platform' => 'windows',
            'status' => 'pending',
            'enrollment_token_hash' => hash('sha256', $plainToken),
            'enrollment_token_expires_at' => now()->addHours(24),
        ]);

        $simulateRace = true;
        Device::updating(function (Device $model) use (&$simulateRace, $device) {
            if ($simulateRace && $model->id === $device->id && $model->status === 'enrolled') {
                throw new UniqueConstraintViolationException(
                    'sqlite',
                    'update "devices" set "hardware_uuid" = ?',
                    ['RACE-HW-UUID-999'],
                    new PDOException("SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'RACE-HW-UUID-999' for key 'devices_hardware_uuid_unique'")
                );
            }
        });

        try {
            $response = $this->postJson('/api/v1/devices/enroll', [
                'enrollment_token' => $plainToken,
                'hardware_uuid' => 'RACE-HW-UUID-999',
                'platform' => 'windows',
                'os_name' => 'Windows 11 Pro',
                'os_version' => '24H2',
            ]);
        } finally {
            $simulateRace = false;
        }

        $response->assertStatus(422)
            ->assertJson([
                'message' => 'This device is already enrolled. Revoke the existing record first.',
            ]);

        $device->refresh();
        $this->assertEquals('pending', $device->status);
        $this->assertNull($device->hardware_uuid);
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
        $this->assertNull($device->hardware_uuid);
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

    public function test_heartbeat_records_online_transition_after_a_logged_outage(): void
    {
        $plainToken = 'dvt_reconnect_probe_token_001';
        $device = Device::factory()->enrolled()->create([
            'employee_id' => $this->employee->id,
            'platform' => 'windows',
            'api_token_hash' => hash('sha256', $plainToken),
            'last_seen_at' => now()->subMinutes(15),
        ]);

        DeviceStatusLog::create([
            'device_id' => $device->id,
            'status' => 'offline',
            'changed_at' => now()->subMinutes(10),
        ]);

        $response = $this->withToken($plainToken)
            ->postJson('/api/v1/devices/heartbeat', [
                'os_name' => 'Windows 11 Pro',
                'os_version' => '24H2',
            ]);

        $response->assertOk();

        $latest = DeviceStatusLog::where('device_id', $device->id)
            ->latest('changed_at')
            ->latest('id')
            ->first();

        $this->assertNotNull($latest);
        $this->assertSame('online', $latest->status);
    }
}
