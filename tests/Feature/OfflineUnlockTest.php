<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Device;
use App\Models\Employee;
use App\Models\User;
use App\Services\OfflineUnlockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class OfflineUnlockTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $nonAdmin;
    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create([
            'name' => 'Security Admin',
            'role' => 'super_admin',
        ]);
        $this->nonAdmin = User::factory()->create([
            'name' => 'Standard User',
            'role' => 'employee',
        ]);
        $this->employee = Employee::factory()->create(['status' => 'active']);
    }

    public function test_enroll_returns_device_secret_once_and_stores_it_encrypted(): void
    {
        $plainEnrollToken = 'ENROLL-ABCD-1234-WXYZ';
        $device = Device::factory()->create([
            'employee_id' => $this->employee->id,
            'platform' => 'android',
            'status' => 'pending',
            'enrollment_token_hash' => hash('sha256', $plainEnrollToken),
            'enrollment_token_expires_at' => now()->addHours(24),
        ]);

        $res = $this->postJson(route('api.v1.devices.enroll'), [
            'enrollment_token' => $plainEnrollToken,
            'hardware_uuid' => 'android-offline-secret-01',
            'platform' => 'android',
            'os_name' => 'Android',
            'os_version' => '14',
            'device_name' => 'Honor-Test',
        ]);

        $res->assertOk()
            ->assertJsonStructure(['device_token', 'device_secret', 'offline_grace_seconds'])
            ->assertJsonPath('offline_grace_seconds', 120);

        $returnedSecret = $res->json('device_secret');
        $this->assertSame(64, strlen($returnedSecret));

        // Raw DB column must be encrypted (not matching plaintext secret)
        $rawCiphertext = DB::table('devices')->where('id', $device->id)->value('device_secret');
        $this->assertNotSame($returnedSecret, $rawCiphertext);
        $this->assertSame($returnedSecret, $device->fresh()->device_secret);

        // Model JSON serialization must keep device_secret hidden
        $this->assertArrayNotHasKey('device_secret', $device->fresh()->toArray());
    }

    public function test_admin_can_generate_hmac_offline_unlock_code_without_logging_secret_or_code(): void
    {
        $secret = OfflineUnlockService::generateSecret();
        $device = Device::factory()->enrolled()->create([
            'employee_id' => $this->employee->id,
            'platform' => 'windows',
            'device_secret' => $secret,
        ]);

        $challenge = '482910';
        $expectedCode = OfflineUnlockService::generateCode($challenge, $secret);
        $this->assertMatchesRegularExpression('/^\d{8}$/', $expectedCode);

        // Guest and non-admin are blocked
        $this->postJson(route('admin.devices.unlock-code', $device), ['challenge' => $challenge])
            ->assertUnauthorized();
        $this->actingAs($this->nonAdmin)
            ->postJson(route('admin.devices.unlock-code', $device), ['challenge' => $challenge])
            ->assertForbidden();

        // Admin receives exact 8-digit HMAC dynamic-truncated code
        $res = $this->actingAs($this->admin)
            ->postJson(route('admin.devices.unlock-code', $device), ['challenge' => $challenge]);

        $res->assertOk()
            ->assertJson([
                'device_uid' => $device->device_uid,
                'challenge' => $challenge,
                'code' => $expectedCode,
            ]);

        // Audit log exists and must NOT contain device_secret or generated code
        $audit = AuditLog::where('action', 'device.offline_unlock_code')->first();
        $this->assertNotNull($audit);
        $this->assertSame('Offline unlock code generated', $audit->action_label);

        $serializedAudit = json_encode($audit->toArray());
        $this->assertStringNotContainsString($secret, $serializedAudit);
        $this->assertStringNotContainsString($expectedCode, $serializedAudit);

        // Device show page renders modal and button
        $this->actingAs($this->admin)
            ->get(route('admin.devices.show', $device))
            ->assertOk()
            ->assertSee('Offline Unlock Code')
            ->assertSee('Generate Offline Unlock Code');
    }

    public function test_unlock_code_route_rejects_device_without_secret_and_enforces_throttle(): void
    {
        $revokedDevice = Device::factory()->revoked()->create([
            'employee_id' => $this->employee->id,
            'device_secret' => null,
        ]);

        $this->actingAs($this->admin)
            ->postJson(route('admin.devices.unlock-code', $revokedDevice), ['challenge' => '123456'])
            ->assertStatus(422);

        $enrolledDevice = Device::factory()->enrolled()->create([
            'employee_id' => $this->employee->id,
            'device_secret' => OfflineUnlockService::generateSecret(),
        ]);

        $throttledAdmin = User::factory()->create(['role' => 'super_admin']);

        // Hit endpoint 20 times (allowed), 21st request must be throttled (429)
        for ($i = 0; $i < 20; $i++) {
            $this->actingAs($throttledAdmin)
                ->postJson(route('admin.devices.unlock-code', $enrolledDevice), ['challenge' => '123456'])
                ->assertOk();
        }

        $this->actingAs($throttledAdmin)
            ->postJson(route('admin.devices.unlock-code', $enrolledDevice), ['challenge' => '123456'])
            ->assertStatus(429);
    }

    public function test_offline_unlock_event_unlocks_device_or_enforces_newer_admin_lock_conflict(): void
    {
        $token = 'dvt_' . Str::random(48);
        $lockedAt = now()->subMinutes(10);
        $device = Device::factory()->enrolled()->create([
            'employee_id' => $this->employee->id,
            'platform' => 'android',
            'api_token_hash' => hash('sha256', $token),
            'admin_locked' => true,
            'admin_locked_at' => $lockedAt,
            'admin_locked_by' => $this->admin->id,
            'locked_state' => true,
        ]);

        // Case 1 Conflict: unlocked_at is BEFORE admin_locked_at -> must stay locked and request relock
        $conflictRes = $this->withToken($token)->postJson(route('api.v1.devices.offline-unlock-event'), [
            'unlocked_at' => $lockedAt->copy()->subMinutes(5)->toIso8601String(),
        ]);

        $conflictRes->assertOk()
            ->assertJson([
                'status' => 'relock_required',
                'should_relock' => true,
                'admin_locked' => true,
            ]);

        $device->refresh();
        $this->assertTrue($device->admin_locked);
        $this->assertTrue($device->locked_state);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'device.offline_unlock_relock',
            'target_id' => $device->id,
        ]);

        // Case 2 Accepted: unlocked_at is AFTER admin_locked_at -> unlock device and clear locked states
        $acceptRes = $this->withToken($token)->postJson(route('api.v1.devices.offline-unlock-event'), [
            'unlocked_at' => $lockedAt->copy()->addMinutes(5)->toIso8601String(),
        ]);

        $acceptRes->assertOk()
            ->assertJson([
                'status' => 'unlocked',
                'should_relock' => false,
                'admin_locked' => false,
            ]);

        $device->refresh();
        $this->assertFalse($device->admin_locked);
        $this->assertNull($device->admin_locked_at);
        $this->assertNull($device->admin_locked_by);
        $this->assertFalse($device->locked_state);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'device.offline_unlock',
            'target_id' => $device->id,
        ]);
    }
}
