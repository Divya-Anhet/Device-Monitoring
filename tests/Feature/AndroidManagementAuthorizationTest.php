<?php

namespace Tests\Feature;

use App\Models\AndroidManagementEnrollment;
use App\Models\Device;
use App\Models\DeviceSupportConsent;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class AndroidManagementAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'https://dpc.example.test';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'android_management.enabled' => true,
            'app.url' => self::HOST,
            'monitoring.android.apk_url' => 'https://apk.example.test/agent.apk',
            'monitoring.android.signature_checksum' => str_repeat('A', 43),
        ]);
    }

    private function organization(User $admin, string $name): string
    {
        $id = (string) Str::uuid();
        DB::table('android_management_organizations')->insert(['id' => $id, 'name' => $name]);
        DB::table('android_management_memberships')->insert(['organization_id' => $id, 'user_id' => $admin->id]);

        return $id;
    }

    private function input(string $mode, string $asset): array
    {
        $zone = array_key_first(config('zones'));

        return [
            'employee_id' => Employee::factory()->create(['status' => 'active'])->id,
            'name' => 'Dashboard QA Device',
            'asset_code' => $asset,
            'platform' => 'android',
            'zone' => $zone,
            'location' => config('zones')[$zone][0],
            'management_mode' => $mode,
        ];
    }

    private function path(Device $device, string $action = ''): string
    {
        $name = 'admin.devices.android-management'.($action ? '.'.$action : '');

        return self::HOST.route($name, $device, false);
    }

    public function test_standard_android_still_provisions_and_enrolls_without_organization_membership(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $this->actingAs($admin)->post(route('admin.devices.store'), $this->input('standard', 'QA-STANDARD'))
            ->assertRedirect()->assertSessionHas('plain_enrollment_token');
        $token = session('plain_enrollment_token');
        $device = Device::where('asset_code', 'QA-STANDARD')->sole();
        $this->assertNull(AndroidManagementEnrollment::find($device->id));
        $this->postJson('/api/v1/devices/enroll', [
            'enrollment_token' => $token, 'platform' => 'android', 'hardware_uuid' => 'qa-standard-android',
            'os_name' => 'Android', 'os_version' => '14', 'accepted_consent' => true,
        ])->assertOk()->assertJsonPath('device_uid', $device->device_uid)->assertJsonMissingPath('android_management');
    }

    public function test_fully_managed_provisioning_authorizes_only_an_allowed_organization(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $memberOrg = $this->organization($admin, 'QA North');
        $otherOrg = $this->organization(User::factory()->create(['role' => 'super_admin']), 'QA South');

        $this->actingAs($admin)->get(route('admin.devices.create'))
            ->assertOk()->assertSee('Standard Monitoring')->assertSee('Fully Managed Android')->assertSee('QA North')->assertDontSee('QA South');
        $input = $this->input('fully_managed', 'QA-MANAGED');
        $this->postJson(route('admin.devices.store'), $input + ['organization_id' => $otherOrg])->assertNotFound();
        $this->assertDatabaseMissing('devices', ['asset_code' => 'QA-MANAGED']);
        $this->post(route('admin.devices.store'), $input + ['organization_id' => $memberOrg])
            ->assertRedirect()->assertSessionMissing('plain_enrollment_token');
        $device = Device::where('asset_code', 'QA-MANAGED')->sole();
        $this->assertNull($device->enrollment_token_hash);
        $this->assertDatabaseHas('android_management_enrollments', [
            'device_id' => $device->id, 'organization_id' => $memberOrg, 'state' => 'authorized', 'identity_hash' => null,
        ]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'android_management.authorized', 'target_id' => $device->id, 'user_id' => $admin->id]);
        $this->freezeSecond();
        $ticket = $this->post($this->path($device, 'issue'))->assertOk()->viewData('token');
        $state = AndroidManagementEnrollment::findOrFail($device->id);
        $this->assertSame(hash('sha256', $ticket), $state->ticket_hash);
        $this->assertSame(900, $state->ticket_expires_at->timestamp - now()->timestamp);
    }

    public function test_existing_device_authorization_requires_membership_and_is_idempotent(): void
    {
        $device = Device::factory()->enrolled()->create(['platform' => 'android']);
        $admin = User::factory()->create(['role' => 'super_admin']);
        $stranger = User::factory()->create(['role' => 'super_admin']);
        $memberOrg = $this->organization($admin, 'QA North');
        $otherOrg = $this->organization($stranger, 'QA South');
        $ordinaryUser = User::factory()->create(['role' => 'employee']);

        $this->actingAs($ordinaryUser)->postJson($this->path($device, 'authorize'), ['organization_id' => $memberOrg])->assertForbidden();
        $this->actingAs($stranger)->postJson($this->path($device, 'authorize'), ['organization_id' => $memberOrg])->assertNotFound();
        $this->assertNull(AndroidManagementEnrollment::find($device->id));
        $this->actingAs($admin)->get(route('admin.devices.show', $device))->assertOk()->assertSee('Authorize Android management');
        $this->get($this->path($device))->assertOk()->assertSee('Standard Monitoring')->assertSee('QA North')->assertDontSee('QA South');

        for ($i = 0; $i < 2; $i++) {
            $this->post($this->path($device, 'authorize'), ['organization_id' => $memberOrg])->assertRedirect();
        }
        $this->assertDatabaseCount('android_management_enrollments', 1);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'android_management.authorized')->count());

        $this->actingAs($stranger)->get($this->path($device))->assertNotFound();
        foreach (['authorize', 'revoke', 'reauthorize', 'issue'] as $action) {
            $this->postJson($this->path($device, $action), ['organization_id' => $otherOrg, 'confirm' => true])->assertNotFound();
        }
    }

    public function test_revoke_and_explicit_recovery_do_not_reactivate_old_credentials_or_tickets(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $org = $this->organization($admin, 'QA North');
        $deviceToken = 'dvt_qa_preexisting_device';
        $device = Device::factory()->enrolled()->create([
            'platform' => 'android', 'api_token_hash' => hash('sha256', $deviceToken),
        ]);
        $this->actingAs($admin)->post($this->path($device, 'authorize'), ['organization_id' => $org])->assertRedirect();
        $identity = hash('sha256', $org.':existing-device-identity');
        AndroidManagementEnrollment::findOrFail($device->id)->update(['state' => 'enrolled', 'identity_hash' => $identity]);

        $ticket = $this->post($this->path($device, 'issue'))->assertOk()->viewData('token');
        $this->postJson($this->path($device, 'revoke'))->assertUnprocessable();
        $this->post($this->path($device, 'revoke'), ['confirm' => '1'])->assertRedirect();
        $this->postJson($this->path($device, 'authorize'), ['organization_id' => $org])->assertConflict();
        $this->post($this->path($device, 'issue'))->assertConflict();
        $this->postJson($this->path($device, 'reauthorize'))->assertUnprocessable();
        $heartbeat = ['android_management' => [
            'protocol' => 1, 'sdk_int' => 34, 'device_owner' => true, 'device_admin_active' => true, 'agent_version' => '1.0.7',
            'usb_data_signaling' => false, 'sensor_permission_grants' => true,
        ]];
        $this->withToken($deviceToken)->postJson(self::HOST.'/api/v1/devices/heartbeat', $heartbeat)
            ->assertOk()->assertJsonMissingPath('android_management');
        $this->assertSame('revoked', AndroidManagementEnrollment::findOrFail($device->id)->state);

        $this->post($this->path($device, 'reauthorize'), ['confirm' => '1'])->assertRedirect();
        $this->postJson(self::HOST.'/api/v1/devices/android-management/prepare', ['enrollment_token' => $ticket])->assertUnauthorized();
        $this->postJson(self::HOST.'/api/v1/devices/heartbeat', $heartbeat)->assertOk()->assertJsonMissingPath('android_management');
        $this->assertDatabaseHas('android_management_enrollments', [
            'device_id' => $device->id, 'organization_id' => $org, 'identity_hash' => $identity, 'state' => 'authorized',
        ]);
        $fresh = $this->post($this->path($device, 'issue'))->assertOk()->viewData('token');
        $recovery = $this->postJson(self::HOST.'/api/v1/devices/enroll', [
            'enrollment_token' => $fresh, 'platform' => 'android', 'hardware_uuid' => 'qa-recovered-hardware',
            'os_name' => 'Android', 'os_version' => '14', 'accepted_consent' => true,
            'support_consent_version' => DeviceSupportConsent::VERSION,
            'android_management' => [
                'protocol' => 1, 'sdk_int' => 34, 'device_owner' => true,
                'device_admin_active' => true, 'enrollment_id' => 'existing-device-identity',
            ],
        ])->assertOk()->assertJsonPath('device_uid', $device->device_uid);
        $this->postJson(self::HOST.'/api/v1/devices/heartbeat', $heartbeat)->assertUnauthorized();
        $this->withToken($recovery->json('device_token'))->postJson(self::HOST.'/api/v1/devices/heartbeat', $heartbeat)
            ->assertOk()->assertJsonPath('android_management.state', 'enrolled');
        foreach (['revoked', 'reauthorized'] as $action) {
            $this->assertDatabaseHas('audit_logs', ['action' => 'android_management.'.$action, 'target_id' => $device->id, 'user_id' => $admin->id]);
        }
    }

    public function test_full_device_revocation_requires_explicit_organization_recovery(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $org = $this->organization($admin, 'QA North');
        $device = Device::factory()->enrolled()->create(['platform' => 'android']);
        $this->actingAs($admin)->post($this->path($device, 'authorize'), ['organization_id' => $org])->assertRedirect();
        $this->post(route('admin.devices.revoke', $device))->assertRedirect();
        $this->post(route('admin.devices.reset-enrollment', $device))->assertRedirect();
        $this->assertTrue($device->fresh()->isRevoked());
        $this->post($this->path($device, 'issue'))->assertConflict();

        $this->post($this->path($device, 'reauthorize'), ['confirm' => '1'])->assertRedirect();
        $this->assertTrue($device->fresh()->isPending());
        $this->assertNull($device->fresh()->api_token_hash);
        $this->assertNull($device->fresh()->enrollment_token_hash);
    }

    public function test_disabled_management_and_forged_windows_mode_do_not_create_a_device(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $org = $this->organization($admin, 'QA North');
        $input = $this->input('fully_managed', 'QA-BLOCKED') + ['organization_id' => $org];
        $this->actingAs($admin)->postJson(route('admin.devices.store'), array_replace($input, ['platform' => 'windows']))
            ->assertUnprocessable();
        config(['android_management.enabled' => false]);
        $this->postJson(route('admin.devices.store'), $input)->assertNotFound();
        $this->assertDatabaseMissing('devices', ['asset_code' => 'QA-BLOCKED']);
        $this->assertDatabaseCount('android_management_enrollments', 0);
    }

    public function test_return_to_standard_preserves_device_and_organization_and_cancels_management_access(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $org = $this->organization($admin, 'QA North');
        $outsider = User::factory()->create(['role' => 'super_admin']);
        $this->organization($outsider, 'QA South');
        $oldToken = 'dvt_existing_fixture';
        $device = Device::factory()->enrolled()->create([
            'platform' => 'android', 'hardware_uuid' => 'android-existing-tablet',
            'api_token_hash' => hash('sha256', $oldToken), 'asset_code' => 'QA-RECOVERY-TABLET',
        ]);
        $this->actingAs($admin)->post($this->path($device, 'authorize'), ['organization_id' => $org])->assertRedirect();
        $policy = DB::table('android_policies')->insertGetId(['organization_id' => $org, 'name' => 'Dormant QA policy']);
        DB::table('android_policy_devices')->insert(['device_id' => $device->id, 'policy_id' => $policy]);
        DB::table('android_kiosk_recoveries')->insert(['device_id' => $device->id, 'recovery_hash' => str_repeat('b', 64)]);
        \App\Models\DeviceActivity::factory()->create(['device_id' => $device->id]);
        $ticket = $this->post($this->path($device, 'issue'))->assertOk()->viewData('token');
        $action = $this->path($device, 'return-to-standard');

        $this->actingAs($outsider)->postJson($action, ['confirm_no_device_owner' => true])->assertNotFound();
        $this->actingAs(User::factory()->create(['role' => 'employee']))
            ->postJson($action, ['confirm_no_device_owner' => true])->assertForbidden();
        $this->actingAs($admin)->postJson($action)->assertUnprocessable();
        $this->postJson(str_replace('https:', 'http:', $action), ['confirm_no_device_owner' => true])->assertForbidden();
        $this->post($action, ['confirm_no_device_owner' => '1'])->assertRedirect(route('admin.devices.show', $device));
        $code = session('plain_enrollment_token');
        $this->assertStringStartsWith('ENROLL-', $code);
        $this->assertDatabaseHas('android_management_enrollments', [
            'device_id' => $device->id, 'state' => AndroidManagementEnrollment::STANDARD_MONITORING,
            'organization_id' => $org, 'ticket_hash' => null,
        ]);
        $this->assertDatabaseHas('android_policy_devices', ['device_id' => $device->id, 'policy_id' => $policy]);
        $this->assertDatabaseHas('android_kiosk_recoveries', ['device_id' => $device->id]);
        $this->assertDatabaseHas('device_activities', ['device_id' => $device->id]);
        $this->assertDatabaseHas('audit_logs', [
            'target_id' => $device->id, 'action' => 'android_management.returned_to_standard', 'user_id' => $admin->id,
        ]);
        $this->assertStringNotContainsString($code, DB::table('audit_logs')->pluck('meta')->implode(' '));
        $this->postJson(self::HOST.'/api/v1/devices/android-management/prepare', ['enrollment_token' => $ticket])->assertUnauthorized();
        $this->post($this->path($device, 'issue'))->assertConflict();
        $this->postJson($action, ['confirm_no_device_owner' => true])->assertConflict();
        $this->withToken($oldToken)->postJson(self::HOST.'/api/v1/devices/heartbeat')->assertUnauthorized();

        $payload = [
            'enrollment_token' => $code, 'platform' => 'android', 'hardware_uuid' => 'android-existing-tablet',
            'os_name' => 'Android', 'os_version' => '14', 'accepted_consent' => true,
        ];
        $this->postJson(self::HOST.'/api/v1/devices/enroll', array_replace($payload, ['hardware_uuid' => 'android-different']))
            ->assertUnprocessable();
        $this->postJson(self::HOST.'/api/v1/devices/enroll', $payload)->assertOk()
            ->assertJsonPath('device_uid', $device->device_uid)->assertJsonMissingPath('android_management');
        $this->postJson(self::HOST.'/api/v1/devices/enroll', $payload)->assertUnauthorized();

        $this->assertDatabaseHas('devices', [
            'id' => $device->id, 'device_uid' => $device->device_uid, 'asset_code' => 'QA-RECOVERY-TABLET',
            'hardware_uuid' => 'android-existing-tablet', 'employee_id' => $device->employee_id,
        ]);
        $this->assertDatabaseCount('devices', 1);
        $this->actingAs($outsider)->get(route('admin.devices.show', $device))->assertNotFound();
        $this->post(route('admin.devices.reset-enrollment', $device))->assertNotFound();
        $this->actingAs($admin)->post(route('admin.devices.reset-enrollment', $device))->assertRedirect()->assertSessionHas('plain_enrollment_token');
        $this->post($this->path($device, 'authorize'), ['organization_id' => $org])->assertRedirect();
        $this->assertSame('authorized', AndroidManagementEnrollment::findOrFail($device->id)->state);
        $this->post($this->path($device, 'issue'))->assertOk();
    }

    public function test_return_to_standard_rejects_any_owner_or_kiosk_enforcement_evidence(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $org = $this->organization($admin, 'QA North');
        $device = Device::factory()->enrolled()->create(['platform' => 'android']);
        $this->actingAs($admin)->post($this->path($device, 'authorize'), ['organization_id' => $org])->assertRedirect();
        $action = $this->path($device, 'return-to-standard');
        $management = AndroidManagementEnrollment::findOrFail($device->id);

        foreach (['enrolled', 'awaiting_check_in', 'owner_lost'] as $state) {
            $management->update(['state' => $state]);
            $this->postJson($action, ['confirm_no_device_owner' => true])->assertConflict();
        }
        $management->update(['state' => 'revoked', 'identity_hash' => str_repeat('a', 64)]);
        $this->postJson($action, ['confirm_no_device_owner' => true])->assertConflict();
        $management->update(['identity_hash' => null, 'state' => 'authorized']);
        $device->update(['capabilities' => ['device_owner' => true]]);
        $this->postJson($action, ['confirm_no_device_owner' => true])->assertConflict();
        $device->update(['capabilities' => null]);

        DB::table('android_kiosk_recoveries')->insert([
            'device_id' => $device->id, 'recovery_hash' => str_repeat('b', 64), 'lease_issued_at' => now()->subDay(),
        ]);
        $this->postJson($action, ['confirm_no_device_owner' => true])->assertConflict();
        $this->assertSame('authorized', $management->fresh()->state);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'android_management.returned_to_standard']);
    }

    public function test_readiness_page_identifies_issues_without_disclosing_configuration_values(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $org = $this->organization($admin, 'QA North');
        $device = Device::factory()->create(['platform' => 'android']);
        $this->actingAs($admin)->post($this->path($device, 'authorize'), ['organization_id' => $org])->assertRedirect();

        config(['app.url' => 'http://bad-origin.example.test', 'monitoring.android.apk_url' => null, 'monitoring.android.signature_checksum' => null]);
        $this->post($this->path($device, 'issue'))->assertServiceUnavailable()
            ->assertSee('Enrollment ticket unavailable')->assertSee('APP_URL')->assertSee('ANDROID_AGENT_APK_URL')->assertSee('ANDROID_AGENT_SIGNATURE_CHECKSUM');
        config(['monitoring.android.apk_url' => 'https://user:fixture-secret@apk.example.test/agent.apk', 'monitoring.android.signature_checksum' => 'invalid-fixture-checksum']);
        $this->post($this->path($device, 'issue'))->assertServiceUnavailable()
            ->assertSee('embedded credentials')->assertSee('unpadded Base64URL')->assertDontSee('fixture-secret')->assertDontSee('invalid-fixture-checksum');
        $this->assertNull(AndroidManagementEnrollment::findOrFail($device->id)->ticket_hash);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'android_management.ticket_issued']);
    }
}
