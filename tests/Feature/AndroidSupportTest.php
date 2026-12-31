<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\DeviceActivity;
use App\Models\DeviceCommand;
use App\Models\Employee;
use App\Models\ScreenSession;
use App\Models\User;
use App\Services\AndroidProvisioningService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class AndroidSupportTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;
    protected Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['role' => 'super_admin']);
        $this->employee = Employee::factory()->create(['status' => 'active']);
    }

    public function test_heartbeat_returns_platform_specific_interval_and_conditional_payload(): void
    {
        $winToken = 'dvt_' . Str::random(48);
        $winDevice = Device::factory()->enrolled()->create([
            'employee_id' => $this->employee->id,
            'platform' => 'windows',
            'api_token_hash' => hash('sha256', $winToken),
            'last_seen_at' => now(),
        ]);

        $androidToken = 'dvt_' . Str::random(48);
        $androidDevice = Device::factory()->enrolled()->create([
            'employee_id' => $this->employee->id,
            'platform' => 'android',
            'api_token_hash' => hash('sha256', $androidToken),
            'last_seen_at' => now(),
        ]);

        $winCmdNoPayload = DeviceCommand::factory()->create([
            'device_id' => $winDevice->id,
            'type' => 'lock',
            'payload' => null,
            'status' => 'pending',
            'issued_by' => $this->admin->id,
        ]);

        $androidCmdWithPayload = DeviceCommand::factory()->create([
            'device_id' => $androidDevice->id,
            'type' => 'lock',
            'payload' => ['reason' => 'lost_device'],
            'status' => 'pending',
            'issued_by' => $this->admin->id,
        ]);

        $winRes = $this->withToken($winToken)->postJson(route('api.v1.devices.heartbeat'), [
            'os_name' => 'Windows 11',
        ]);

        $winRes->assertOk()
            ->assertJsonPath('heartbeat_interval', 5);

        $winPending = $winRes->json('pending_commands');
        $this->assertCount(1, $winPending);
        $this->assertSame($winCmdNoPayload->id, $winPending[0]['id']);
        $this->assertSame('lock', $winPending[0]['type']);
        $this->assertArrayNotHasKey('payload', $winPending[0]);

        $androidRes = $this->withToken($androidToken)->postJson(route('api.v1.devices.heartbeat'), [
            'os_name' => 'Android',
            'os_version' => '14',
        ]);

        $androidRes->assertOk()
            ->assertJsonPath('heartbeat_interval', 30);

        $androidPending = $androidRes->json('pending_commands');
        $this->assertCount(1, $androidPending);
        $this->assertSame($androidCmdWithPayload->id, $androidPending[0]['id']);
        $this->assertSame(['reason' => 'lost_device'], $androidPending[0]['payload']);
    }

    public function test_android_restart_requires_the_agent_to_report_device_owner_support(): void
    {
        $token = 'dvt_' . Str::random(48);
        $device = Device::factory()->enrolled()->create([
            'employee_id' => $this->employee->id,
            'platform' => 'android',
            'api_token_hash' => hash('sha256', $token),
            'last_seen_at' => now(),
        ]);

        $this->actingAs($this->admin)
            ->getJson(route('admin.devices.live', $device))
            ->assertOk()->assertJsonPath('restart_available', false);

        $this->post(route('admin.devices.commands.store', $device), ['type' => 'restart'])
            ->assertRedirect()->assertSessionHas('error');
        $this->assertDatabaseMissing('device_commands', ['device_id' => $device->id, 'type' => 'restart']);

        $this->withToken($token)->postJson(route('api.v1.devices.heartbeat'), [
            'capabilities' => ['restart' => true],
        ])->assertOk();

        $this->getJson(route('admin.devices.live', $device))
            ->assertOk()->assertJsonPath('restart_available', true);
        $this->post(route('admin.devices.commands.store', $device), ['type' => 'restart'])->assertRedirect();
        $this->assertDatabaseHas('device_commands', [
            'device_id' => $device->id,
            'type' => 'restart',
            'status' => 'pending',
        ]);
    }

    public function test_android_removal_revokes_reporting_and_immediately_marks_the_device_offline(): void
    {
        $token = 'dvt_' . Str::random(48);
        $device = Device::factory()->enrolled()->create([
            'employee_id' => $this->employee->id,
            'platform' => 'android',
            'api_token_hash' => hash('sha256', $token),
            'browser_token_hash' => Str::random(64),
            'admin_locked' => true,
            'last_seen_at' => now(),
        ]);

        $this->withToken($token)->postJson(route('api.v1.devices.uninstall'))->assertConflict();
        $this->assertNull($device->refresh()->uninstalled_at);

        $device->update(['admin_locked' => false]);
        $this->postJson(route('api.v1.devices.uninstall'))->assertOk();

        $device->refresh();
        $this->assertNotNull($device->uninstalled_at);
        $this->assertNull($device->api_token_hash);
        $this->assertNull($device->browser_token_hash);
        $this->assertFalse($device->isOnline());
        $this->actingAs($this->admin)->get(route('admin.dashboard'))
            ->assertOk()->assertSee('ended Android monitoring and started removal');
    }

    public function test_android_device_stays_online_longer_and_scheduler_respects_platform_thresholds(): void
    {
        $windowsDevice = Device::factory()->enrolled()->create([
            'employee_id' => $this->employee->id,
            'platform' => 'windows',
            'last_seen_at' => now()->subSeconds(90),
        ]);

        $androidDevice = Device::factory()->enrolled()->create([
            'employee_id' => $this->employee->id,
            'platform' => 'android',
            'last_seen_at' => now()->subSeconds(90),
        ]);

        // At 90s: Windows limit is 60s (offline), Android limit is 120s (still online)
        $this->assertFalse($windowsDevice->isOnline());
        $this->assertTrue($androidDevice->isOnline());

        $this->artisan('monitoring:detect-offline-devices')
            ->assertSuccessful();

        $this->assertDatabaseHas('device_status_logs', [
            'device_id' => $windowsDevice->id,
            'status' => 'offline',
        ]);
        $this->assertDatabaseMissing('device_status_logs', [
            'device_id' => $androidDevice->id,
            'status' => 'offline',
        ]);

        // Command timeout: Windows=120s, Android=300s -> at 180s old, Windows times out, Android stays pending
        $winCmd = DeviceCommand::factory()->create([
            'device_id' => $windowsDevice->id,
            'type' => 'lock',
            'status' => 'pending',
            'issued_by' => $this->admin->id,
        ]);
        $winCmd->created_at = now()->subSeconds(180);
        $winCmd->save();

        $androidCmd = DeviceCommand::factory()->create([
            'device_id' => $androidDevice->id,
            'type' => 'lock',
            'status' => 'pending',
            'issued_by' => $this->admin->id,
        ]);
        $androidCmd->created_at = now()->subSeconds(180);
        $androidCmd->save();

        $this->artisan('monitoring:timeout-commands')
            ->assertSuccessful();

        $this->assertSame('failed', $winCmd->fresh()->status);
        $this->assertSame('timeout', $winCmd->fresh()->result_message);
        $this->assertSame('pending', $androidCmd->fresh()->status);
    }

    public function test_android_provisioning_qr_renders_on_token_banner_and_labels_are_platform_neutral(): void
    {
        config([
            'monitoring.android.apk_url' => 'https://mdm.example.com/downloads/agent.apk',
            'monitoring.android.signature_checksum' => 'abc123checksum',
            'monitoring.android.show_provisioning_qr' => true,
        ]);

        $res = $this->actingAs($this->admin)
            ->followingRedirects()
            ->post(route('admin.devices.store'), [
                'employee_id' => $this->employee->id,
                'name' => 'Pixel-8-Corporate',
                'asset_code' => 'AST-PIXEL-8',
                'platform' => 'android',
                'zone' => 'Chennai',
                'location' => 'Head Office',
            ]);

        $res->assertOk()
            ->assertSee('Android Enterprise Provisioning QR')
            ->assertSee('<svg', false);

        $json = app(AndroidProvisioningService::class)->json('ENROLL-TEST-1234-5678');
        $decoded = json_decode($json, true);
        $this->assertSame('com.company.deviceagent/.AdminReceiver', $decoded['android.app.extra.PROVISIONING_DEVICE_ADMIN_COMPONENT_NAME']);
        $this->assertSame('https://mdm.example.com/downloads/agent.apk', $decoded['android.app.extra.PROVISIONING_DEVICE_ADMIN_PACKAGE_DOWNLOAD_LOCATION']);
        $this->assertSame('abc123checksum', $decoded['android.app.extra.PROVISIONING_DEVICE_ADMIN_SIGNATURE_CHECKSUM']);
        $this->assertSame('ENROLL-TEST-1234-5678', $decoded['android.app.extra.PROVISIONING_ADMIN_EXTRAS_BUNDLE']['enrollment_token']);

        $this->assertSame('com.android.chrome', DeviceActivity::formatProcessName('com.android.chrome', 'android'));
        $this->assertSame('notepad.exe', DeviceActivity::formatProcessName('notepad.exe.exe', 'windows'));

        $reportRes = $this->actingAs($this->admin)->get(route('admin.reports.login-logout'));
        $reportRes->assertOk()
            ->assertSee('Device User')
            ->assertDontSee('Windows User');
    }

    public function test_android_provisioning_qr_is_hidden_when_feature_flag_is_false(): void
    {
        $this->assertFalse(config('monitoring.android.show_provisioning_qr'));

        $res = $this->actingAs($this->admin)
            ->followingRedirects()
            ->post(route('admin.devices.store'), [
                'employee_id' => $this->employee->id,
                'name' => 'Honor-Pad-Demo',
                'asset_code' => 'AST-HONOR-PAD',
                'platform' => 'android',
                'zone' => 'Chennai',
                'location' => 'Head Office',
            ]);

        $res->assertOk()
            ->assertSee('Enrollment Credentials Generated (One-Time View)')
            ->assertSee('ENROLL-')
            ->assertDontSee('Android Enterprise Provisioning QR')
            ->assertDontSee('Scan on the factory-reset device welcome screen');
    }

    public function test_android_screen_view_requires_fresh_interactive_consent_and_discards_frames_on_stop(): void
    {
        $this->freezeTime();
        Storage::fake('local');
        $token = 'dvt_'.Str::random(48);
        $device = Device::factory()->enrolled()->create([
            'employee_id' => $this->employee->id,
            'platform' => 'android',
            'api_token_hash' => hash('sha256', $token),
            'last_seen_at' => now(),
            'admin_locked' => false,
        ]);
        $this->actingAs($this->admin)->get(route('admin.devices.show', $device))
            ->assertOk()->assertSee('Request Screen View')->assertSee('Requires employee consent')->assertDontSee('Skip consent');
        $screenRequest = route('admin.devices.screen-sessions.store', $device);
        $this->postJson($screenRequest)->assertUnprocessable();
        $this->withToken($token)->postJson('/api/v1/devices/heartbeat', [
            'capabilities' => ['screen_view' => true, 'remote_control' => false],
        ])->assertOk()->assertJsonPath('support_consent_version', null);
        $this->postJson($screenRequest)->assertUnprocessable();
        $this->postJson('/api/v1/devices/support-consent', ['version' => 999])->assertUnprocessable();
        $this->postJson('/api/v1/devices/support-consent', ['version' => 1])
            ->assertOk()->assertJsonPath('support_consent_version', 1);
        $this->postJson('/api/v1/devices/support-consent', ['version' => 1])->assertOk();
        $this->assertDatabaseCount('device_support_consents', 1);
        $this->assertDatabaseHas('device_support_consents', [
            'device_id' => $device->id,
            'employee_id' => $this->employee->id,
            'version' => 1,
        ]);
        $created = $this->postJson(route('admin.devices.screen-sessions.store', $device), ['requires_consent' => false])
            ->assertCreated();
        $session = ScreenSession::findOrFail($created->json('session_id'));

        // The regular Android heartbeat can arrive after the Windows approval deadline.
        $this->travel(35)->seconds();
        $this->artisan('monitoring:maintain-screen-sessions')->assertSuccessful();
        $this->withToken($token)->postJson('/api/v1/devices/heartbeat', [
            'capabilities' => ['screen_view' => true, 'remote_control' => false],
        ])
            ->assertOk()
            ->assertJsonPath('screen_session.id', $session->id)
            ->assertJsonPath('screen_session.status', 'requested')
            ->assertJsonPath('screen_session.frame_interval_ms', 750)
            ->assertJsonPath('screen_session.requires_consent', true)
            ->assertJsonPath('screen_session.approval_scope', null)
            ->assertJsonPath('screen_session.approval_seconds_remaining', 55);

        $this->postJson("/api/v1/devices/screen-sessions/{$session->id}/acknowledge")
            ->assertOk()->assertJsonPath('status', 'awaiting_consent');
        $this->getJson(route('admin.screen-sessions.status', $session))
            ->assertOk()->assertJsonPath('status', 'awaiting_consent');

        $respond = route('api.v1.devices.screen-sessions.respond', $session);
        foreach (['standing', 'admin_bypass'] as $mode) {
            $this->postJson($respond, ['allow' => true, 'consent_mode' => $mode])->assertUnprocessable();
        }
        $frame = route('api.v1.devices.screen-sessions.frame', $session);
        $upload = fn () => $this->call('POST', $frame, [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'HTTP_ACCEPT' => 'application/json',
            'CONTENT_TYPE' => 'image/jpeg',
        ], "\xFF\xD8\xFFtest");

        $upload()->assertUnprocessable();
        $this->postJson($respond, ['allow' => true, 'consent_mode' => 'interactive'])
            ->assertOk()->assertJsonPath('status', 'active');
        $upload()->assertOk()->assertJsonPath('continue', true);
        Storage::disk('local')->assertExists($session->frameStoragePath());

        $this->postJson(route('api.v1.devices.screen-sessions.end', $session), ['reason' => 'employee_stopped'])
            ->assertOk()->assertJsonPath('status', 'ended');
        $upload()->assertUnprocessable();
        Storage::disk('local')->assertMissing($session->frameStoragePath());
        foreach (['device.support_consent', 'screen.request', 'screen.allow', 'screen.end'] as $action) {
            $this->assertDatabaseHas('audit_logs', ['action' => $action]);
        }

        $stalled = ScreenSession::findOrFail($this->postJson($screenRequest)->assertCreated()->json('session_id'));
        $stalled->update(['status' => 'active', 'started_at' => now()->subSeconds(20)]);
        $this->artisan('monitoring:maintain-screen-sessions')->assertSuccessful();
        $this->assertDatabaseHas('screen_sessions', ['id' => $stalled->id, 'status' => 'ended', 'end_reason' => 'frame_stream_lost']);

        $nextSession = ScreenSession::findOrFail($this->postJson($screenRequest)->assertCreated()->json('session_id'));
        $nextEmployee = Employee::factory()->create(['status' => 'active']);
        $this->post(route('admin.devices.reassign', $device), ['employee_id' => $nextEmployee->id])->assertRedirect();
        $this->postJson(route('api.v1.devices.screen-sessions.respond', $nextSession), [
            'allow' => true, 'consent_mode' => 'interactive',
        ])->assertUnprocessable();
        $this->getJson('/api/v1/devices/status')->assertOk()->assertJsonPath('support_consent_version', null);
        $this->postJson($screenRequest)->assertUnprocessable();
    }


    public function test_unlock_clears_locked_badge_when_agent_reports_unlocked_state(): void
    {
        $token = 'dvt_' . Str::random(48);
        $androidDevice = Device::factory()->enrolled()->create([
            'employee_id' => $this->employee->id,
            'platform' => 'android',
            'api_token_hash' => hash('sha256', $token),
            'last_seen_at' => now(),
            'admin_locked' => false,
            'locked_state' => false,
        ]);

        // 1. Admin issues lock -> agent executes lock
        $this->actingAs($this->admin)
            ->post(route('admin.devices.commands.store', $androidDevice), ['type' => 'lock'])
            ->assertRedirect();

        $hb1 = $this->withToken($token)->postJson(route('api.v1.devices.heartbeat'), [
            'locked_state' => false,
        ]);
        $hb1->assertOk()->assertJsonPath('admin_locked', true);
        $lockCmdId = $hb1->json('pending_commands.0.id');

        $this->withToken($token)
            ->postJson(route('api.v1.devices.commands.result', $lockCmdId), [
                'status' => 'success',
                'message' => 'Admin lock active (mode: overlay+lockNow)',
            ])
            ->assertOk();

        $this->assertTrue((bool) $androidDevice->fresh()->locked_state);

        // 2. Admin issues unlock -> agent executes unlock and heartbeats unlocked state
        $this->actingAs($this->admin)
            ->post(route('admin.devices.commands.store', $androidDevice), ['type' => 'unlock'])
            ->assertRedirect();

        $hb2 = $this->withToken($token)->postJson(route('api.v1.devices.heartbeat'), [
            'locked_state' => true,
        ]);
        $hb2->assertOk()->assertJsonPath('admin_locked', false);
        $unlockCmdId = $hb2->json('pending_commands.0.id');

        $this->withToken($token)
            ->postJson(route('api.v1.devices.commands.result', $unlockCmdId), [
                'status' => 'success',
                'message' => 'Admin lock released',
            ])
            ->assertOk();

        $hb3 = $this->withToken($token)->postJson(route('api.v1.devices.heartbeat'), [
            'locked_state' => false,
        ]);
        $hb3->assertOk()->assertJsonPath('admin_locked', false);

        $fresh = $androidDevice->fresh();
        $this->assertFalse((bool) $fresh->admin_locked);
        $this->assertFalse((bool) $fresh->locked_state);

        $liveRes = $this->actingAs($this->admin)
            ->getJson(route('admin.devices.live', $fresh));
        $liveRes->assertOk()
            ->assertJson([
                'status' => 'Online',
                'admin_locked' => false,
                'locked_state' => false,
            ]);
    }
}
