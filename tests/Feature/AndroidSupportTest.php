<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\DeviceActivity;
use App\Models\DeviceCommand;
use App\Models\Employee;
use App\Models\User;
use App\Services\AndroidProvisioningService;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

    public function test_screen_view_is_disabled_and_rejected_for_android_devices(): void
    {
        $androidDevice = Device::factory()->enrolled()->create([
            'employee_id' => $this->employee->id,
            'platform' => 'android',
            'last_seen_at' => now(),
            'admin_locked' => false,
            'locked_state' => false,
        ]);

        $showRes = $this->actingAs($this->admin)->get(route('admin.devices.show', $androidDevice));
        $showRes->assertOk()
            ->assertSee('title="Not supported on Android yet (Phase B)"', false)
            ->assertDontSee('Request view-only screen access? The employee will see a consent prompt before sharing.');

        $this->actingAs($this->admin)
            ->post(route('admin.devices.screen-sessions.store', $androidDevice))
            ->assertRedirect()
            ->assertSessionHas('error', 'Screen viewing is not supported on Android yet (Phase B).');

        $this->actingAs($this->admin)
            ->postJson(route('admin.devices.screen-sessions.store', $androidDevice))
            ->assertStatus(422)
            ->assertJson(['message' => 'Screen viewing is not supported on Android yet (Phase B).']);

        $this->assertDatabaseCount('screen_sessions', 0);

        // Windows device still succeeds normally
        $windowsDevice = Device::factory()->enrolled()->create([
            'employee_id' => $this->employee->id,
            'platform' => 'windows',
            'last_seen_at' => now(),
            'admin_locked' => false,
            'locked_state' => false,
        ]);

        $this->actingAs($this->admin)
            ->postJson(route('admin.devices.screen-sessions.store', $windowsDevice))
            ->assertCreated();

        $this->assertDatabaseHas('screen_sessions', [
            'device_id' => $windowsDevice->id,
            'status' => 'requested',
        ]);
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
