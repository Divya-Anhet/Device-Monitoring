<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Device;
use App\Models\EmmCommand;
use App\Models\EmmDevice;
use App\Models\EmmPolicy;
use App\Models\EmmPolicyAssignment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class EmmIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $employeeUser;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        $this->admin = User::factory()->create([
            'name' => 'Super Admin',
            'role' => 'super_admin',
            'password' => Hash::make('AdminPass123!'),
        ]);

        $this->employeeUser = User::factory()->create([
            'name' => 'Employee',
            'role' => 'employee',
            'password' => Hash::make('UserPass123!'),
        ]);

        config([
            'emm.enabled' => true,
            'emm.wipe_enabled' => false,
            'emm.manageengine.base_url' => 'https://mdm.manageengine.example',
            'emm.manageengine.accounts_url' => 'https://accounts.zoho.example',
            'emm.manageengine.client_id' => 'test_client_id',
            'emm.manageengine.client_secret' => 'test_client_secret',
            'emm.manageengine.refresh_token' => 'test_refresh_token',
        ]);
    }

    public function test_emm_routes_require_super_admin(): void
    {
        $this->get(route('admin.emm.index'))->assertRedirect(route('admin.login'));

        $this->actingAs($this->employeeUser)
            ->get(route('admin.emm.index'))
            ->assertForbidden();

        $this->actingAs($this->admin)
            ->get(route('admin.emm.index'))
            ->assertOk()
            ->assertSee('EMM Provider: Manageengine');
    }

    public function test_emm_check_command_reports_missing_and_fake_connected_states(): void
    {
        config(['emm.manageengine.client_id' => null]);
        $this->artisan('emm:check')->assertExitCode(1);

        config(['emm.manageengine.client_id' => 'test_client_id']);
        Http::fake([
            'https://accounts.zoho.example/oauth/v2/token' => Http::response([
                'access_token' => 'zoho_fake_token',
                'expires_in' => 3600,
            ], 200),
            'https://mdm.manageengine.example/api/v1/mdm/devices' => Http::response([
                'devices' => [
                    ['device_id' => '1001', 'device_name' => 'Honor Pad 9', 'model' => 'HEY2-W09', 'os_version' => '14'],
                ],
            ], 200),
        ]);

        $this->artisan('emm:check')->assertExitCode(0);
    }

    public function test_sync_devices_and_link_basic_device_without_altering_enrollment(): void
    {
        Http::fake([
            'https://accounts.zoho.example/oauth/v2/token' => Http::response(['access_token' => 'tok', 'expires_in' => 3600], 200),
            'https://mdm.manageengine.example/api/v1/mdm/devices' => Http::response([
                'devices' => [
                    ['device_id' => 'ME-901', 'device_name' => 'Honor Pad 9 Warehouse', 'serial_number' => 'SN-HP9-01', 'model' => 'Honor Pad 9', 'os_version' => '14', 'status' => 'enrolled'],
                ],
            ], 200),
        ]);

        $this->actingAs($this->admin)
            ->post(route('admin.emm.devices.sync'))
            ->assertRedirect()
            ->assertSessionHas('status');

        $emmDevice = EmmDevice::where('external_device_id', 'ME-901')->first();
        $this->assertNotNull($emmDevice);

        $basicAndroid = Device::factory()->enrolled()->create(['platform' => 'android', 'name' => 'Honor Pad 9 Basic']);
        $this->actingAs($this->admin)
            ->patch(route('admin.emm.devices.link', $emmDevice), ['device_id' => $basicAndroid->id])
            ->assertRedirect();

        $this->assertSame($basicAndroid->id, $emmDevice->fresh()->device_id);
        $this->assertDatabaseHas('audit_logs', ['action' => 'emm.devices_synced']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'emm.device_linked']);
    }

    public function test_policy_builder_versioning_publish_assign_and_unsupported_detection(): void
    {
        $emmDevice = EmmDevice::create([
            'provider' => 'manageengine',
            'external_device_id' => 'ME-777',
            'device_name' => 'Honor Pad 9 QA',
            'status' => 'enrolled',
        ]);

        // Create v1 with supported settings
        $this->actingAs($this->admin)
            ->post(route('admin.emm.policies.store'), [
                'name' => 'Warehouse Kiosk Policy',
                'description' => 'Restrict camera and enable single app kiosk',
                'passcode_min_length' => 6,
                'disable_camera' => 1,
                'kiosk_mode' => 'single',
                'kiosk_allowed_packages' => 'com.company.deviceagent',
            ])
            ->assertRedirect(route('admin.emm.index'));

        $policy = EmmPolicy::where('name', 'Warehouse Kiosk Policy')->firstOrFail();
        $this->assertSame(1, $policy->current_version);

        Http::fake([
            'https://accounts.zoho.example/oauth/v2/token' => Http::response(['access_token' => 'tok', 'expires_in' => 3600], 200),
            'https://mdm.manageengine.example/api/v1/mdm/profiles' => Http::response(['profile_id' => 'PROF-55'], 200),
            'https://mdm.manageengine.example/api/v1/mdm/profiles/PROF-55/payloads/*' => Http::response(['status' => 'ok'], 200),
            'https://mdm.manageengine.example/api/v1/mdm/profiles/PROF-55/publish' => Http::response(['status' => 'published'], 200),
            'https://mdm.manageengine.example/api/v1/mdm/devices/ME-777/profiles' => Http::response(['status' => 'assigned'], 200),
        ]);

        $this->actingAs($this->admin)
            ->post(route('admin.emm.policies.assign', $policy), ['emm_device_id' => $emmDevice->id])
            ->assertRedirect()
            ->assertSessionHas('status');

        $assignment = EmmPolicyAssignment::where('emm_policy_id', $policy->id)->latest('id')->firstOrFail();
        $this->assertSame('applied', $assignment->compliance_status);

        // Update to v2 including unconfirmed per-app permission policy -> marked unsupported, never Applied
        $this->actingAs($this->admin)
            ->patch(route('admin.emm.policies.update', $policy), [
                'name' => 'Warehouse Kiosk Policy',
                'passcode_min_length' => 8,
                'camera_permission_policy' => 'deny',
                'kiosk_mode' => 'none',
            ])
            ->assertRedirect(route('admin.emm.index'));

        $policy->refresh();
        $this->assertSame(2, $policy->current_version);

        $this->actingAs($this->admin)
            ->post(route('admin.emm.policies.assign', $policy), ['emm_device_id' => $emmDevice->id])
            ->assertRedirect();

        $v2Assignment = EmmPolicyAssignment::where('emm_policy_id', $policy->id)->latest('id')->firstOrFail();
        $this->assertSame('unsupported', $v2Assignment->compliance_status);
        $this->assertStringContainsString('per_app_permissions:camera_policy', (string) $v2Assignment->error_reason);
    }

    public function test_emm_apps_lock_and_gated_wipe_with_no_auto_retry(): void
    {
        $emmDevice = EmmDevice::create([
            'provider' => 'manageengine',
            'external_device_id' => 'ME-888',
            'device_name' => 'Honor Pad 9 Ops',
            'status' => 'enrolled',
        ]);

        // Wipe disabled by default -> hidden in UI and blocked on POST without hitting provider
        $this->actingAs($this->admin)
            ->get(route('admin.emm.devices.show', $emmDevice))
            ->assertOk()
            ->assertSee('EMM Remote Wipe is disabled');

        Http::fake([
            'https://accounts.zoho.example/oauth/v2/token' => Http::response(['access_token' => 'tok', 'expires_in' => 3600], 200),
            'https://mdm.manageengine.example/api/v1/mdm/devices/ME-888/apps' => Http::response(['status' => 'ok'], 200),
            'https://mdm.manageengine.example/api/v1/mdm/blacklist/devices' => Http::response(['status' => 'ok'], 200),
            'https://mdm.manageengine.example/api/v1/mdm/devices/ME-888/actions/lock' => Http::response(['message' => 'Device offline'], 503),
            'https://mdm.manageengine.example/api/v1/mdm/devices/ME-888/actions/complete_wipe' => Http::response(['status' => 'ok'], 200),
        ]);

        $this->actingAs($this->admin)
            ->post(route('admin.emm.devices.commands', $emmDevice), [
                'command_type' => 'wipe',
                'confirm_device_name' => 'Honor Pad 9 Ops',
                'password' => 'AdminPass123!',
            ])
            ->assertRedirect()
            ->assertSessionHas('error');

        Http::assertNothingSent();

        // Install & block apps succeed
        $this->actingAs($this->admin)
            ->post(route('admin.emm.devices.commands', $emmDevice), [
                'command_type' => 'install_app',
                'app_ids_csv' => '101,102',
            ])
            ->assertSessionHas('status');

        $this->actingAs($this->admin)
            ->post(route('admin.emm.devices.commands', $emmDevice), [
                'command_type' => 'block_app',
                'app_group_ids_csv' => '501',
            ])
            ->assertSessionHas('status');

        // Lock failure (503) is NOT retried automatically (exactly 1 lock POST)
        $this->actingAs($this->admin)
            ->post(route('admin.emm.devices.commands', $emmDevice), [
                'command_type' => 'lock',
            ])
            ->assertSessionHas('error');

        $lockCmd = EmmCommand::where('emm_device_id', $emmDevice->id)->where('command_type', 'lock')->firstOrFail();
        $this->assertSame('failed', $lockCmd->status);
        $this->assertSame(0, $lockCmd->retry_count);
        Http::assertSentCount(4); // 1 oauth + 1 install + 1 block + 1 lock (no retry)

        // When explicitly enabled + confirmed, wipe executes once and logs audit
        config(['emm.wipe_enabled' => true]);
        $this->actingAs($this->admin)
            ->post(route('admin.emm.devices.commands', $emmDevice), [
                'command_type' => 'wipe',
                'confirm_device_name' => 'Honor Pad 9 Ops',
                'password' => 'AdminPass123!',
            ])
            ->assertSessionHas('status');

        $this->assertNotNull(AuditLog::where('action', 'emm.command_wipe')->first());
    }

    public function test_offline_device_duplicate_command_group_assignment_and_compliance_sync(): void
    {
        $offlineDevice = EmmDevice::create([
            'provider' => 'manageengine',
            'external_device_id' => 'ME-OFF-1',
            'device_name' => 'Honor Pad 9 Offline',
            'status' => 'offline',
        ]);

        Http::fake([
            'https://accounts.zoho.example/oauth/v2/token' => Http::response(['access_token' => 'tok', 'expires_in' => 3600], 200),
            'https://mdm.manageengine.example/api/v1/mdm/profiles' => Http::response(['profile_id' => 'PROF-GRP'], 200),
            'https://mdm.manageengine.example/api/v1/mdm/profiles/PROF-GRP/payloads/*' => Http::response(['status' => 'ok'], 200),
            'https://mdm.manageengine.example/api/v1/mdm/profiles/PROF-GRP/publish' => Http::response(['status' => 'published'], 200),
            'https://mdm.manageengine.example/api/v1/mdm/groups/GRP-42/profiles' => Http::response(['status' => 'assigned'], 200),
            'https://mdm.manageengine.example/api/v1/mdm/devices/ME-ON-2/profiles' => Http::response([
                'profiles' => [['profile_id' => 'PROF-GRP', 'status' => 'executed']],
            ], 200),
        ]);

        // Offline device rejects mutating lock with zero provider HTTP calls
        $this->actingAs($this->admin)
            ->post(route('admin.emm.devices.commands', $offlineDevice), ['command_type' => 'lock'])
            ->assertSessionHas('error');

        Http::assertNothingSent();

        // Duplicate in-flight command is rejected
        $onlineDevice = EmmDevice::create([
            'provider' => 'manageengine',
            'external_device_id' => 'ME-ON-2',
            'device_name' => 'Honor Pad 9 Online',
            'status' => 'enrolled',
        ]);
        EmmCommand::create([
            'emm_device_id' => $onlineDevice->id,
            'command_type' => 'lock',
            'status' => 'pending',
            'issued_by' => $this->admin->id,
        ]);

        $this->actingAs($this->admin)
            ->post(route('admin.emm.devices.commands', $onlineDevice), ['command_type' => 'lock'])
            ->assertSessionHas('error');

        Http::assertNothingSent();

        // Group assignment & compliance sync
        $this->actingAs($this->admin)
            ->post(route('admin.emm.policies.store'), [
                'name' => 'Group Policy',
                'passcode_min_length' => 6,
            ])
            ->assertRedirect();

        $policy = EmmPolicy::where('name', 'Group Policy')->firstOrFail();

        $this->actingAs($this->admin)
            ->post(route('admin.emm.policies.assign', $policy), [
                'target_type' => 'group',
                'external_group_id' => 'GRP-42',
                'group_name' => 'Warehouse Tablets',
            ])
            ->assertSessionHas('status');

        $this->assertDatabaseHas('emm_policy_assignments', [
            'emm_policy_id' => $policy->id,
            'target_type' => 'group',
            'external_group_id' => 'GRP-42',
            'compliance_status' => 'applied',
        ]);

        // Compliance sync updates device assignment from ManageEngine response
        EmmPolicyAssignment::create([
            'emm_policy_id' => $policy->id,
            'emm_policy_version_id' => $policy->versions()->firstOrFail()->id,
            'target_type' => 'device',
            'emm_device_id' => $onlineDevice->id,
            'compliance_status' => 'pending',
        ]);

        $this->actingAs($this->admin)
            ->post(route('admin.emm.devices.sync-compliance', $onlineDevice))
            ->assertSessionHas('status');

        $this->assertDatabaseHas('emm_policy_assignments', [
            'emm_device_id' => $onlineDevice->id,
            'compliance_status' => 'applied',
        ]);
    }
}
