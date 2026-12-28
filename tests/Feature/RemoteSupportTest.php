<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\DeviceSupportConsent;
use App\Models\RemoteSupportSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class RemoteSupportTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'dvt_remote_support_device_qa';

    private function device(string $platform): Device
    {
        $device = Device::factory()->enrolled()->create([
            'platform' => $platform,
            'api_token_hash' => hash('sha256', self::TOKEN),
            'last_seen_at' => now(),
            'admin_locked' => false,
            'locked_state' => false,
        ]);
        $device->rustdesk_peer_id = '123456789';
        $device->save();

        return $device;
    }

    public function test_feature_is_disabled_by_default_and_does_not_change_heartbeat_payload(): void
    {
        $device = $this->device('windows');
        $this->actingAs(User::factory()->create(['role' => 'super_admin']))
            ->post(route('admin.devices.remote-support.store', $device))->assertNotFound();
        $this->withToken(self::TOKEN)->postJson('/api/v1/devices/heartbeat', [])
            ->assertOk()->assertJsonMissingPath('remote_support');
        $this->assertDatabaseCount('remote_support_sessions', 0);
    }

    public function test_android_invitation_requires_consent_and_audits_handoff_and_native_connection_separately(): void
    {
        config([
            'monitoring.remote_support.enabled' => true,
            'monitoring.remote_support.audit_url' => 'https://rustdesk.example.test',
            'monitoring.remote_support.audit_token' => 'mock-read-only-token',
        ]);
        $device = $this->device('android');
        $admin = User::factory()->create(['role' => 'super_admin']);
        $this->actingAs($admin);
        $start = route('admin.devices.remote-support.store', $device);
        $this->get(route('admin.devices.show', $device))
            ->assertOk()->assertSee(route('admin.devices.remote-support', $device));
        $this->postJson(route('admin.devices.remote-session.store', $device))->assertUnprocessable();
        $this->assertDatabaseCount('device_commands', 0);
        $this->assertDatabaseCount('remote_sessions', 0);
        $this->withToken(self::TOKEN)->postJson('/api/v1/devices/heartbeat', [
            'capabilities' => ['remote_control' => true],
        ])->assertOk()->assertJsonPath('remote_support', null);
        $this->post($start)->assertUnprocessable();
        DeviceSupportConsent::acceptFor($device);

        $this->post($start)->assertRedirect(route('admin.devices.remote-support', $device));
        $session = RemoteSupportSession::sole();
        $this->get(route('admin.devices.remote-support', $device))
            ->assertOk()->assertSee('Waiting for the employee to accept in Device Agent.');
        $launch = route('admin.devices.remote-support.launch', [$device, $session]);
        $this->post($start)->assertConflict();
        $this->post($launch)->assertConflict();
        $this->postJson('/api/v1/devices/heartbeat', [
            'capabilities' => ['remote_control' => true],
        ])->assertOk()->assertJsonPath('remote_support.id', $session->id);

        $wrongToken = 'dvt_other_device';
        Device::factory()->enrolled()->create(['api_token_hash' => hash('sha256', $wrongToken)]);
        $respond = "/api/v1/devices/remote-support/{$session->id}/respond";
        $this->withToken($wrongToken)->postJson($respond, ['allow' => true])->assertForbidden();
        $this->withToken(self::TOKEN)->postJson($respond, ['allow' => true])->assertOk()->assertJsonPath('status', 'approved');
        $this->withToken(self::TOKEN)->postJson($respond, ['allow' => true])->assertOk();
        $this->assertDatabaseHas('remote_support_sessions', ['id' => $session->id, 'provider_started_at' => null]);

        $this->actingAs(User::factory()->create(['role' => 'super_admin']))->post($launch)->assertForbidden();
        $this->actingAs($admin)->post($launch)->assertOk()->assertSee('rustdesk://connection/new/123456789');
        $session->refresh();
        $this->assertSame('handed_off', $session->status);
        $this->assertNull($session->provider_started_at);
        $this->travel(20)->seconds();
        $startedAt = $session->handed_off_at->timestamp + 1;
        Http::fake(['https://rustdesk.example.test/api/audits/conn*' => Http::response([
            'data' => [
                ['remote' => '123456789', 'local' => 'wrong-peer', 'conn_type' => 0, 'created_at' => $startedAt],
                ['remote' => '123456789', 'local' => 'admin-PC', 'conn_type' => 0, 'created_at' => $startedAt, 'end_time' => $startedAt + 8],
            ],
        ])]);

        $this->post(route('admin.devices.remote-support.verify', [$device, $session]), ['controller_peer_id' => 'admin-PC'])
            ->assertRedirect();
        $session->refresh();
        $this->assertSame(8, $session->provider_ended_at->timestamp - $session->provider_started_at->timestamp);
        $this->get(route('admin.devices.remote-support', $device))
            ->assertOk()->assertSee('RustDesk connected')->assertSee('8s');
        foreach (['requested', 'approved', 'handed_off', 'connection_verified', 'disconnect_verified'] as $action) {
            $this->assertDatabaseHas('audit_logs', ['action' => 'remote_support.'.$action, 'target_id' => $session->id]);
        }
        $this->assertDatabaseCount('remote_support_sessions', 1);
        $this->post(route('admin.devices.remote-support.close', [$device, $session]))->assertRedirect();
        $this->assertSame('closed', $session->fresh()->status);
    }

    public function test_android_denial_and_timeout_clear_the_invitation_without_handoff(): void
    {
        config(['monitoring.remote_support.enabled' => true]);
        $device = $this->device('android');
        DeviceSupportConsent::acceptFor($device);
        $this->actingAs(User::factory()->create(['role' => 'super_admin']))->withToken(self::TOKEN);
        $ready = ['capabilities' => ['remote_control' => true]];
        $heartbeat = '/api/v1/devices/heartbeat';
        $this->postJson($heartbeat, $ready)->assertOk();
        $start = route('admin.devices.remote-support.store', $device);
        $page = route('admin.devices.remote-support', $device);
        $this->post($start)->assertRedirect($page);
        $first = RemoteSupportSession::sole();
        $respond = "/api/v1/devices/remote-support/{$first->id}/respond";
        $this->postJson($respond, ['allow' => false])->assertOk()->assertJsonPath('status', 'denied');
        $this->postJson($heartbeat, $ready)->assertOk()->assertJsonPath('remote_support', null);
        $this->post(route('admin.devices.remote-support.launch', [$device, $first]))->assertNotFound();

        $this->post($start)->assertRedirect($page);
        $second = RemoteSupportSession::latest('id')->firstOrFail();
        $this->travel(4)->minutes();
        $this->postJson($heartbeat, $ready)->assertOk()->assertJsonPath('remote_support', null);
        $this->postJson("/api/v1/devices/remote-support/{$second->id}/respond", ['allow' => true])->assertNotFound();
        $this->get($page)->assertOk()->assertSee('Expired');
        $this->assertNull($second->fresh()->handed_off_at);
    }

    public function test_windows_can_decline_and_an_expired_request_cannot_be_approved(): void
    {
        config(['monitoring.remote_support.enabled' => true]);
        $device = $this->device('windows');
        $this->actingAs(User::factory()->create(['role' => 'super_admin']))->withToken(self::TOKEN);
        $start = route('admin.devices.remote-support.store', $device);
        $this->post($start)->assertUnprocessable();
        $this->postJson('/api/v1/devices/heartbeat', ['capabilities' => ['remote_control' => true]])->assertOk();
        $this->post($start)->assertRedirect();
        $session = RemoteSupportSession::sole();
        $this->postJson("/api/v1/devices/remote-support/{$session->id}/respond", ['allow' => false])
            ->assertOk()->assertJsonPath('status', 'denied');
        $this->post(route('admin.devices.remote-support.launch', [$device, $session]))->assertNotFound();

        $this->post($start)->assertRedirect();
        $second = RemoteSupportSession::latest('id')->firstOrFail();
        $this->travel(4)->minutes();
        $this->postJson("/api/v1/devices/remote-support/{$second->id}/respond", ['allow' => true])->assertNotFound();
        $this->assertNull($second->fresh()->responded_at);
    }
}
