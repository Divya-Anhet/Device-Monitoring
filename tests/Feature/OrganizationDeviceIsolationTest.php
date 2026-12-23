<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\PolicyProfile;
use App\Models\ScreenSession;
use App\Models\DeviceActivity;
use App\Models\DeviceCommand;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrganizationDeviceIsolationTest extends TestCase
{
    use RefreshDatabase;

    private function bindDevice(Device $device, User $admin, string $organization): void
    {
        config(['android_management.enabled' => true]);
        $this->artisan('android-management:authorize', [
            'organization' => $organization,
            'admin-email' => $admin->email,
            'device-uid' => $device->device_uid,
        ])->assertSuccessful();
    }

    public function test_device_inventory_and_direct_management_respect_membership(): void
    {
        $adminA = User::factory()->create(['role' => 'super_admin']);
        $adminB = User::factory()->create(['role' => 'super_admin']);
        $deviceA = Device::factory()->create(['platform' => 'android', 'name' => 'Private Company A device']);
        $deviceB = Device::factory()->create(['platform' => 'android', 'name' => 'Private Company B device']);
        $legacy = Device::factory()->create(['platform' => 'windows', 'name' => 'Unbound Windows device']);
        $this->bindDevice($deviceA, $adminA, 'Company A');
        $this->bindDevice($deviceB, $adminB, 'Company B');

        $session = ScreenSession::create([
            'device_id' => $deviceA->id, 'requested_by' => $adminA->id, 'status' => 'requested',
            'requested_at' => now(), 'requires_consent' => true,
        ]);
        config(['android_management.enabled' => false]);
        $this->actingAs($adminB);
        $this->get(route('admin.devices.index'))->assertOk()
            ->assertSee($deviceB->name)->assertSee($legacy->name)->assertDontSee($deviceA->name);
        $this->get(route('admin.devices.show', $deviceA))->assertNotFound();
        $this->getJson(route('admin.devices.live', $deviceA))->assertNotFound();
        $this->get(route('admin.devices.browser', $deviceA))->assertNotFound();
        $this->post(route('admin.devices.commands.store', $deviceA), ['type' => 'lock'])->assertNotFound();
        $this->post(route('admin.devices.screen-sessions.store', $deviceA))->assertNotFound();
        $this->get(route('admin.devices.remote-support', $deviceA))->assertNotFound();
        $this->get(route('admin.screen-sessions.frame', $session))->assertNotFound();
        $this->getJson(route('admin.screen-sessions.status', $session))->assertNotFound();
        $this->post(route('admin.screen-sessions.stop', $session))->assertNotFound();
        $this->assertDatabaseMissing('device_commands', ['device_id' => $deviceA->id]);

        $this->actingAs($adminA)->get(route('admin.devices.show', $deviceA))->assertOk()->assertSee($deviceA->name);
        $this->getJson(route('admin.devices.live', $deviceA))->assertOk();
        $this->get(route('admin.devices.show', $legacy))->assertOk();
    }

    public function test_reports_and_exports_exclude_other_organizations(): void
    {
        $adminA = User::factory()->create(['role' => 'super_admin']);
        $adminB = User::factory()->create(['role' => 'super_admin']);
        $device = Device::factory()->create(['platform' => 'android']);
        DeviceActivity::factory()->create([
            'device_id' => $device->id,
            'type' => 'app_focus',
            'app_name' => 'Company A Private Application',
            'started_at' => now()->subMinute(),
        ]);
        $this->bindDevice($device, $adminA, 'Company A');

        $url = route('admin.reports.device-activity', ['device_id' => $device->id, 'export' => 'csv']);
        $denied = $this->actingAs($adminB)->get($url)->assertOk();
        $this->assertStringNotContainsString('Company A Private Application', $denied->streamedContent());
        $allowed = $this->actingAs($adminA)->get($url)->assertOk();
        $this->assertStringContainsString('Company A Private Application', $allowed->streamedContent());
    }

    public function test_policy_assignments_and_audit_exports_do_not_expose_other_devices(): void
    {
        $adminA = User::factory()->create(['role' => 'super_admin']);
        $adminB = User::factory()->create(['role' => 'super_admin']);
        $deviceA = Device::factory()->create(['platform' => 'android', 'name' => 'Audit Private Device A']);
        $this->bindDevice($deviceA, $adminA, 'Company A');
        $profile = PolicyProfile::create(['name' => 'Lab Policy', 'platform' => 'android', 'version' => 1, 'settings' => []]);
        $payload = ['target_type' => 'device', 'target_id' => $deviceA->id];

        $this->actingAs($adminB)->post(route('admin.policies.assign', $profile), $payload)->assertNotFound();
        $this->actingAs($adminA)->post(route('admin.policies.assign', $profile), $payload)->assertRedirect();
        $this->actingAs($adminB)->patch(route('admin.policies.update', $profile), ['name' => 'Denied name'])->assertNotFound();
        $this->delete(route('admin.policies.destroy', $profile))->assertNotFound();
        $this->get(route('admin.policies.index'))->assertOk()->assertDontSee($deviceA->device_uid);

        $audit = route('admin.audit-logs.index', ['export' => 'csv']);
        $this->assertStringNotContainsString($deviceA->device_uid, $this->get($audit)->assertOk()->streamedContent());
        $this->assertStringContainsString($deviceA->device_uid, $this->actingAs($adminA)->get($audit)->assertOk()->streamedContent());
    }

    public function test_other_devices_do_not_receive_a_managed_devices_identity_on_legacy_enrollment_conflict(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $device = Device::factory()->create([
            'platform' => 'android', 'status' => 'enrolled', 'hardware_uuid' => 'organization-a-hardware',
        ]);
        $this->bindDevice($device, $admin, 'Company A');
        $token = 'ENROLL-ABCD-ABCD-ABCD';
        Device::factory()->create([
            'platform' => 'android', 'status' => 'pending',
            'enrollment_token_hash' => hash('sha256', $token), 'enrollment_token_expires_at' => now()->addHour(),
        ]);

        $response = $this->postJson(route('api.v1.devices.enroll'), [
            'enrollment_token' => $token, 'platform' => 'android',
            'hardware_uuid' => 'organization-a-hardware', 'os_name' => 'Android', 'os_version' => '14',
            'accepted_consent' => true,
        ])->assertUnprocessable()->assertExactJson(['message' => 'This device is already registered. Contact IT.']);
        $response->assertDontSee($device->device_uid);
    }

    public function test_another_device_bearer_cannot_report_a_command_result(): void
    {
        $adminA = User::factory()->create(['role' => 'super_admin']);
        $deviceA = Device::factory()->create(['platform' => 'android', 'status' => 'enrolled']);
        $this->bindDevice($deviceA, $adminA, 'Company A');
        $token = 'isolated-fixture-device-bearer';
        Device::factory()->create(['status' => 'enrolled', 'api_token_hash' => hash('sha256', $token)]);
        $command = DeviceCommand::create([
            'device_id' => $deviceA->id, 'issued_by' => $adminA->id, 'type' => 'lock', 'status' => 'pending',
        ]);

        $this->withToken($token)->postJson(route('api.v1.devices.commands.result', $command), [
            'status' => 'success',
        ])->assertForbidden();
        $this->assertSame('pending', $command->fresh()->status);
    }
}

