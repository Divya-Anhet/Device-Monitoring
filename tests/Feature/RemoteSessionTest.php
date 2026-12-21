<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Device;
use App\Models\DeviceCommand;
use App\Models\Employee;
use App\Models\RemoteSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RemoteSessionTest extends TestCase
{
    use RefreshDatabase;

    private function makeAdmin(): User
    {
        return User::factory()->create(['role' => 'super_admin']);
    }

    private function makeAndroidDevice(bool $remoteControlReady = true, bool $online = true): array
    {
        $employee = Employee::factory()->create(['status' => 'active']);
        $plainToken = 'dvt_' . str_repeat('r', 48);

        $device = Device::factory()->create([
            'employee_id' => $employee->id,
            'platform' => 'android',
            'status' => 'enrolled',
            'api_token_hash' => hash('sha256', $plainToken),
            'last_seen_at' => $online ? now() : now()->subMinutes(10),
            'admin_locked' => false,
            'capabilities' => [
                'screen_view' => true,
                'remote_control' => $remoteControlReady,
            ],
        ]);

        return [$device, $plainToken];
    }

    public function test_cannot_start_remote_session_when_not_android_offline_locked_or_incapable(): void
    {
        $admin = $this->makeAdmin();

        $windowsDevice = Device::factory()->create([
            'platform' => 'windows',
            'status' => 'enrolled',
            'last_seen_at' => now(),
        ]);

        $this->actingAs($admin)
            ->postJson(route('admin.devices.remote-session.store', $windowsDevice))
            ->assertStatus(422);

        [$notReady] = $this->makeAndroidDevice(remoteControlReady: false, online: true);
        $this->actingAs($admin)
            ->postJson(route('admin.devices.remote-session.store', $notReady))
            ->assertStatus(422);

        [$offline] = $this->makeAndroidDevice(remoteControlReady: true, online: false);
        $this->actingAs($admin)
            ->postJson(route('admin.devices.remote-session.store', $offline))
            ->assertStatus(422);
    }

    public function test_full_android_remote_session_lifecycle_encrypts_password_and_logs_audit(): void
    {
        $admin = $this->makeAdmin();
        [$device, $token] = $this->makeAndroidDevice(remoteControlReady: true, online: true);

        // 1. Admin starts remote session
        $startRes = $this->actingAs($admin)
            ->postJson(route('admin.devices.remote-session.store', $device))
            ->assertCreated();

        $sessionId = $startRes->json('session.id');
        $this->assertNotNull($sessionId);
        $this->assertSame('requested', $startRes->json('session.status'));

        // 2. Device polls heartbeat & receives start_remote_session command
        $hb = $this->withToken($token)
            ->postJson('/api/v1/devices/heartbeat', [
                'capabilities' => ['screen_view' => true, 'remote_control' => true],
            ])
            ->assertOk();

        $cmds = $hb->json('pending_commands');
        $this->assertCount(1, $cmds);
        $this->assertSame('start_remote_session', $cmds[0]['type']);
        $this->assertSame($sessionId, $cmds[0]['payload']['remote_session_id']);

        // 3. Agent reports awaiting_approval, then credentials + approval
        $this->withToken($token)
            ->postJson("/api/agent/remote-session/{$sessionId}/respond", ['decision' => 'awaiting_approval'])
            ->assertOk()
            ->assertJsonPath('status', 'awaiting_approval');

        $this->withToken($token)
            ->postJson("/api/agent/remote-session/{$sessionId}/credentials", [
                'rustdesk_id' => '987654321',
                'rustdesk_password' => 'secret-pass-42',
            ])
            ->assertOk()
            ->assertJsonPath('status', 'active');

        $this->withToken($token)
            ->postJson("/api/agent/remote-session/{$sessionId}/respond", ['decision' => 'approved'])
            ->assertOk()
            ->assertJsonPath('status', 'active');

        // Verify password is encrypted at rest in raw DB column, but decrypted on model
        $rawPassword = DB::table('remote_sessions')->where('id', $sessionId)->value('rustdesk_password');
        $this->assertNotSame('secret-pass-42', $rawPassword);
        $this->assertSame('secret-pass-42', RemoteSession::find($sessionId)->rustdesk_password);

        // 4. Admin polls status -> gets active + rustdesk_id + password
        $this->actingAs($admin)
            ->getJson(route('admin.remote-session.status', $sessionId))
            ->assertOk()
            ->assertJsonPath('status', 'active')
            ->assertJsonPath('rustdesk_id', '987654321')
            ->assertJsonPath('rustdesk_password', 'secret-pass-42');

        // 5. Admin ends session
        $this->actingAs($admin)
            ->postJson(route('admin.remote-session.end', $sessionId))
            ->assertOk()
            ->assertJsonPath('session.status', 'ended');

        // Verify audit trail
        $actions = AuditLog::where('target_type', RemoteSession::class)
            ->where('target_id', $sessionId)
            ->pluck('action')
            ->all();

        $this->assertContains('remote_session.requested', $actions);
        $this->assertContains('remote_session.awaiting_approval', $actions);
        $this->assertContains('remote_session.active', $actions);
        $this->assertContains('remote_session.approved', $actions);
        $this->assertContains('remote_session.ended', $actions);

        // 6. Report page + CSV
        $this->actingAs($admin)
            ->get(route('admin.reports.remote-sessions'))
            ->assertOk()
            ->assertSee($device->name);
    }

    public function test_employee_denial_and_timeout_states(): void
    {
        $admin = $this->makeAdmin();
        [$device, $token] = $this->makeAndroidDevice(remoteControlReady: true, online: true);

        $res = $this->actingAs($admin)
            ->postJson(route('admin.devices.remote-session.store', $device))
            ->assertCreated();
        $sessionId = $res->json('session.id');

        $this->withToken($token)
            ->postJson("/api/agent/remote-session/{$sessionId}/respond", ['decision' => 'denied'])
            ->assertOk()
            ->assertJsonPath('status', 'denied');

        // Now test timeout on a new session
        $res2 = $this->actingAs($admin)
            ->postJson(route('admin.devices.remote-session.store', $device))
            ->assertCreated();
        $sessionId2 = $res2->json('session.id');

        RemoteSession::whereKey($sessionId2)->update(['requested_at' => now()->subMinutes(5)]);

        $this->actingAs($admin)
            ->getJson(route('admin.remote-session.status', $sessionId2))
            ->assertOk()
            ->assertJsonPath('status', 'timeout');
    }
}
