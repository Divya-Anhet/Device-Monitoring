<?php

namespace Tests\Feature;

use App\Models\AndroidManagementEnrollment;
use App\Models\Device;
use App\Models\DeviceSupportConsent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AndroidManagementEnrollmentTest extends TestCase
{
    use RefreshDatabase;

    private const ENROLL = '/api/v1/devices/enroll';
    private const PREPARE = '/api/v1/devices/android-management/prepare';
    private const HEARTBEAT = '/api/v1/devices/heartbeat';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'android_management.enabled' => true,
            'app.url' => 'https://dpc.example.test',
            'monitoring.android.apk_url' => 'https://apps.example.test/device-agent.apk',
            'monitoring.android.signature_checksum' => str_repeat('a', 43),
        ]);
    }

    private function authorize(Device $device, User $admin, string $organization = 'Pilot'): AndroidManagementEnrollment
    {
        $this->artisan('android-management:authorize', [
            'organization' => $organization, 'admin-email' => $admin->email, 'device-uid' => $device->device_uid,
        ])->assertSuccessful();

        return AndroidManagementEnrollment::findOrFail($device->id);
    }

    private function ticket(Device $device, User $admin): string
    {
        $response = $this->actingAs($admin)->post('https://dpc.example.test'.route('admin.devices.android-management.issue', $device, false));
        $response->assertOk()->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertNull(session('plain_enrollment_token'));
        $qr = json_decode($response->viewData('qr'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('com.company.deviceagent/.AdminReceiver', $qr['android.app.extra.PROVISIONING_DEVICE_ADMIN_COMPONENT_NAME']);
        $this->assertSame($response->viewData('token'), $qr['android.app.extra.PROVISIONING_ADMIN_EXTRAS_BUNDLE']['enrollment_token']);

        return $response->viewData('token');
    }

    private function enrollment(string $token, string $hardware = 'android-first-hardware', string $identity = 'enrollment-id-1'): array
    {
        return [
            'enrollment_token' => $token,
            'platform' => 'android',
            'os_name' => 'Android',
            'os_version' => '14',
            'hardware_uuid' => $hardware,
            'accepted_consent' => true,
            'support_consent_version' => DeviceSupportConsent::VERSION,
            'android_management' => [
                'protocol' => 1, 'sdk_int' => 34, 'device_owner' => true,
                'device_admin_active' => true, 'enrollment_id' => $identity,
            ],
        ];
    }

    private function secure(string $path): string
    {
        return 'https://dpc.example.test'.$path;
    }

    public function test_issued_ticket_enrolls_once_and_owner_status_requires_authenticated_check_in(): void
    {
        $device = Device::factory()->create(['platform' => 'android', 'status' => 'pending']);
        $admin = User::factory()->create(['role' => 'super_admin']);
        $management = $this->authorize($device, $admin);
        $ticket = $this->ticket($device, $admin);
        $this->assertSame(hash('sha256', $ticket), $management->fresh()->ticket_hash);
        $this->postJson($this->secure(self::PREPARE), ['enrollment_token' => $ticket])
            ->assertOk()->assertExactJson(['organization_id' => $management->organization_id]);

        $input = $this->enrollment($ticket);
        $invalid = $input;
        $invalid['android_management']['device_owner'] = false;
        $this->postJson($this->secure(self::ENROLL), $invalid)->assertUnprocessable();
        $this->postJson('http://dpc.example.test'.self::ENROLL, $input)->assertForbidden();

        $first = $this->postJson($this->secure(self::ENROLL), $input)->assertOk()
            ->assertJsonPath('device_uid', $device->device_uid)
            ->assertJsonPath('android_management.state', 'awaiting_check_in');
        $this->assertNull($management->fresh()->ticket_hash);
        $this->assertDatabaseCount('devices', 1);
        $this->postJson($this->secure(self::ENROLL), $input)->assertUnauthorized();
        $this->assertStringNotContainsString($ticket, DB::table('audit_logs')->pluck('meta')->implode(' '));

        $report = ['android_management' => [
            'protocol' => 1, 'sdk_int' => 34, 'agent_version' => '1.0.7', 'device_owner' => true,
            'device_admin_active' => true, 'usb_data_signaling' => false, 'sensor_permission_grants' => true,
        ]];
        $this->postJson($this->secure(self::HEARTBEAT), $report)->assertUnauthorized();
        $this->withToken($first->json('device_token'))->postJson($this->secure(self::HEARTBEAT), $report)
            ->assertOk()->assertJsonPath('android_management.state', 'enrolled');
        $this->assertNotNull($management->fresh()->reported_at);

        $report['android_management']['device_owner'] = false;
        $this->postJson($this->secure(self::HEARTBEAT), $report)
            ->assertOk()->assertJsonPath('android_management.state', 'owner_lost');
        $this->assertSame('owner_lost', $management->fresh()->state);
    }

    public function test_expiration_rotation_and_organization_membership_are_enforced(): void
    {
        $device = Device::factory()->create(['platform' => 'android', 'status' => 'pending']);
        $otherDevice = Device::factory()->create(['platform' => 'android', 'status' => 'pending']);
        $admin = User::factory()->create(['role' => 'super_admin']);
        $otherAdmin = User::factory()->create(['role' => 'super_admin']);
        $management = $this->authorize($device, $admin);
        $this->authorize($otherDevice, $otherAdmin, 'Another client');

        $this->actingAs($otherAdmin)->get(route('admin.devices.android-management', $device))->assertNotFound();
        $this->actingAs($otherAdmin)->post($this->secure(route('admin.devices.android-management.issue', $device, false)))->assertNotFound();
        $this->actingAs($otherAdmin)->post(route('admin.devices.revoke', $device))->assertNotFound();
        $this->actingAs($otherAdmin)->post(route('admin.devices.reset-enrollment', $device))->assertNotFound();
        $this->actingAs($otherAdmin)->post(route('admin.devices.commands.store', $device), ['type' => 'restart'])->assertNotFound();

        $first = $this->ticket($device, $admin);
        $second = $this->ticket($device, $admin);
        $this->postJson($this->secure(self::PREPARE), ['enrollment_token' => $first])->assertUnauthorized();
        $this->travel(16)->minutes();
        $this->postJson($this->secure(self::PREPARE), ['enrollment_token' => $second])->assertUnauthorized();
        $this->postJson($this->secure(self::ENROLL), $this->enrollment($second))->assertUnauthorized();

        $third = $this->ticket($device, $admin);
        DB::table('android_management_memberships')->where('organization_id', $management->organization_id)->delete();
        $this->postJson($this->secure(self::ENROLL), $this->enrollment($third))->assertUnauthorized();
    }

    public function test_recovery_preserves_the_record_rejects_other_hardware_and_rotates_credentials(): void
    {
        $device = Device::factory()->create(['platform' => 'android', 'status' => 'pending']);
        $admin = User::factory()->create(['role' => 'super_admin']);
        $this->authorize($device, $admin);

        $first = $this->postJson($this->secure(self::ENROLL), $this->enrollment($this->ticket($device, $admin)))->assertOk();
        $recoveryTicket = $this->ticket($device, $admin);
        $this->postJson($this->secure(self::ENROLL), $this->enrollment($recoveryTicket, 'android-after-reset', 'different-device'))
            ->assertConflict();
        $recovered = $this->postJson($this->secure(self::ENROLL), $this->enrollment($recoveryTicket, 'android-after-reset'))
            ->assertOk()->assertJsonPath('device_uid', $device->device_uid);
        $this->assertDatabaseCount('devices', 1);
        $this->assertSame('android-after-reset', $device->fresh()->hardware_uuid);
        $this->assertNotSame($first->json('device_token'), $recovered->json('device_token'));
        $this->withToken($first->json('device_token'))->postJson($this->secure(self::HEARTBEAT))->assertUnauthorized();
        $this->withToken($recovered->json('device_token'))->postJson($this->secure(self::HEARTBEAT))
            ->assertOk()->assertJsonMissingPath('android_management');
    }

    public function test_qr_requires_https_and_a_valid_signing_checksum(): void
    {
        $device = Device::factory()->create(['platform' => 'android', 'status' => 'pending']);
        $admin = User::factory()->create(['role' => 'super_admin']);
        $management = $this->authorize($device, $admin);
        $this->actingAs($admin)->post('http://dpc.example.test'.route('admin.devices.android-management.issue', $device, false))
            ->assertServiceUnavailable();
        config(['monitoring.android.signature_checksum' => 'bad']);
        $this->post($this->secure(route('admin.devices.android-management.issue', $device, false)))->assertServiceUnavailable();
        $this->assertNull($management->fresh()->ticket_hash);
    }

    public function test_legacy_enrollment_remains_available_only_to_unbound_records(): void
    {
        $device = Device::factory()->create(['platform' => 'android', 'status' => 'pending']);
        $legacyToken = 'ENROLL-TEST-1234-5678';
        $device->update(['enrollment_token_hash' => hash('sha256', $legacyToken), 'enrollment_token_expires_at' => now()->addHour()]);
        $body = $this->enrollment($legacyToken);
        unset($body['android_management']);
        $this->postJson(self::ENROLL, $body)->assertOk()->assertJsonMissingPath('android_management');
        $this->assertNull(AndroidManagementEnrollment::find($device->id));

        $bound = Device::factory()->create(['platform' => 'android', 'status' => 'pending']);
        $bound->update(['enrollment_token_hash' => hash('sha256', $legacyToken), 'enrollment_token_expires_at' => now()->addHour()]);
        $this->authorize($bound, User::factory()->create(['role' => 'super_admin']));
        $body['hardware_uuid'] = 'different-hardware';
        $this->postJson(self::ENROLL, $body)->assertUnauthorized();
        $this->assertSame('pending', $bound->fresh()->status);
    }
}
