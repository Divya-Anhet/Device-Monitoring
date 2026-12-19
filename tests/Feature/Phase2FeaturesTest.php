<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\DeviceConsent;
use App\Models\Employee;
use App\Models\SecurityAlert;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class Phase2FeaturesTest extends TestCase
{
    use RefreshDatabase;

    private function makeAdmin(): User
    {
        return User::factory()->create(['role' => 'super_admin']);
    }

    private function makeDevice(string $platform = 'windows', bool $remoteReady = true): array
    {
        $employee = Employee::factory()->create(['status' => 'active']);
        $plainToken = 'dvt_' . str_repeat('p', 48);

        $device = Device::factory()->create([
            'employee_id' => $employee->id,
            'platform' => $platform,
            'status' => 'enrolled',
            'api_token_hash' => hash('sha256', $plainToken),
            'browser_token_hash' => hash('sha256', 'browser_' . str_repeat('b', 48)),
            'last_seen_at' => now(),
            'admin_locked' => false,
            'capabilities' => [
                'device_owner' => $platform === 'android',
                'remote_control' => $remoteReady,
                'screen_view' => true,
                'tamper_protection' => 'full',
            ],
        ]);

        return [$device, $plainToken];
    }

    public function test_consent_create_revoke_and_skip_vs_fallback_on_remote_session(): void
    {
        $admin = $this->makeAdmin();
        [$device, $token] = $this->makeDevice('windows', true);

        // Without consent -> requires_approval = true
        $this->actingAs($admin)
            ->postJson(route('admin.devices.remote-session.store', $device))
            ->assertCreated();

        $hb1 = $this->withToken($token)->postJson('/api/v1/devices/heartbeat')->assertOk();
        $this->assertTrue($hb1->json('pending_commands.0.payload.requires_approval'));
        $this->assertFalse($hb1->json('consent_valid'));

        // Close first session
        $sess1Id = $hb1->json('pending_commands.0.payload.remote_session_id');
        $this->actingAs($admin)->postJson(route('admin.remote-session.end', $sess1Id))->assertOk();

        // Accept consent via agent API
        $this->withToken($token)
            ->postJson('/api/v1/devices/consents', ['version' => 1])
            ->assertOk()
            ->assertJsonPath('consent_valid', true);

        // With valid consent -> requires_approval = false (skip dialog)
        $this->actingAs($admin)
            ->postJson(route('admin.devices.remote-session.store', $device))
            ->assertCreated();

        $hb2 = $this->withToken($token)->postJson('/api/v1/devices/heartbeat')->assertOk();
        $this->assertFalse($hb2->json('pending_commands.0.payload.requires_approval'));
        $this->assertTrue($hb2->json('consent_valid'));

        $sess2Id = $hb2->json('pending_commands.0.payload.remote_session_id');
        $this->actingAs($admin)->postJson(route('admin.remote-session.end', $sess2Id))->assertOk();

        // Admin revokes remote_control consent -> falls back to requires_approval = true
        $rcConsent = DeviceConsent::where('device_id', $device->id)
            ->where('consent_type', 'remote_control')
            ->firstOrFail();

        $this->actingAs($admin)
            ->post(route('admin.consents.revoke', $rcConsent))
            ->assertRedirect();

        $this->actingAs($admin)
            ->postJson(route('admin.devices.remote-session.store', $device))
            ->assertCreated();

        $hb3 = $this->withToken($token)->postJson('/api/v1/devices/heartbeat')->assertOk();
        $this->assertTrue($hb3->json('pending_commands.0.payload.requires_approval'));

        // Consents report
        $this->actingAs($admin)
            ->get(route('admin.reports.consents'))
            ->assertOk()
            ->assertSee($device->device_uid);
    }

    public function test_windows_remote_session_flow(): void
    {
        $admin = $this->makeAdmin();
        [$device, $token] = $this->makeDevice('windows', true);

        $res = $this->actingAs($admin)
            ->postJson(route('admin.devices.remote-session.store', $device))
            ->assertCreated();

        $sessionId = $res->json('session.id');

        $this->withToken($token)
            ->postJson("/api/agent/remote-session/{$sessionId}/credentials", [
                'rustdesk_id' => '555666777',
                'rustdesk_password' => 'win-pass-99',
            ])
            ->assertOk()
            ->assertJsonPath('status', 'active');

        $this->actingAs($admin)
            ->getJson(route('admin.remote-session.status', $sessionId))
            ->assertOk()
            ->assertJsonPath('rustdesk_id', '555666777')
            ->assertJsonPath('rustdesk_password', 'win-pass-99');

        $this->actingAs($admin)
            ->postJson(route('admin.remote-session.end', $sessionId))
            ->assertOk()
            ->assertJsonPath('session.status', 'ended');
    }

    public function test_update_server_url_command_validates_https_and_allowlisted_domain(): void
    {
        $admin = $this->makeAdmin();
        [$device, $token] = $this->makeDevice('android', true);

        // Rejects http://
        $this->actingAs($admin)
            ->postJson(route('admin.devices.commands.store', $device), [
                'type' => 'update_server_url',
                'server_url' => 'http://deicemonitoring.duckdns.org',
            ])
            ->assertStatus(422);

        // Rejects non-allow-listed domain
        $this->actingAs($admin)
            ->postJson(route('admin.devices.commands.store', $device), [
                'type' => 'update_server_url',
                'server_url' => 'https://evil.example.com',
            ])
            ->assertStatus(422);

        // Accepts allow-listed HTTPS domain
        $this->actingAs($admin)
            ->post(route('admin.devices.commands.store', $device), [
                'type' => 'update_server_url',
                'server_url' => 'https://deicemonitoring.duckdns.org',
            ])
            ->assertRedirect();

        $hb = $this->withToken($token)->postJson('/api/v1/devices/heartbeat')->assertOk();
        $this->assertSame('update_server_url', $hb->json('pending_commands.0.type'));
        $this->assertSame('https://deicemonitoring.duckdns.org', $hb->json('pending_commands.0.payload.server_url'));
    }

    public function test_tamper_alerts_raised_and_acknowledged(): void
    {
        $admin = $this->makeAdmin();
        [$device, $token] = $this->makeDevice('windows', true);

        // Heartbeat with policy drift & extension policy disabled raises alerts
        $this->withToken($token)
            ->postJson('/api/v1/devices/heartbeat', [
                'capabilities' => [
                    'tamper_protection' => 'limited',
                    'extension_policy_enforced' => false,
                ],
            ])
            ->assertOk();

        $this->assertDatabaseHas('security_alerts', [
            'device_id' => $device->id,
            'alert_type' => 'policy_drift',
        ]);
        $this->assertDatabaseHas('security_alerts', [
            'device_id' => $device->id,
            'alert_type' => 'extension_stopped',
        ]);

        // Unexpected offline raises alert
        $device->update(['last_seen_at' => now()->subMinutes(10)]);
        Artisan::call('monitoring:detect-offline-devices');
        $this->assertDatabaseHas('security_alerts', [
            'device_id' => $device->id,
            'alert_type' => 'unexpected_offline',
        ]);

        $alert = SecurityAlert::where('device_id', $device->id)->firstOrFail();

        $this->actingAs($admin)
            ->get(route('admin.reports.tamper-alerts'))
            ->assertOk()
            ->assertSee($device->device_uid);

        $this->actingAs($admin)
            ->post(route('admin.security-alerts.acknowledge', $alert))
            ->assertRedirect();

        $this->assertNotNull($alert->fresh()->acknowledged_at);
    }
}
