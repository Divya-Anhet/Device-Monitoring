<?php

namespace Tests\Feature;

use App\Models\AndroidManagementEnrollment;
use App\Models\Device;
use App\Models\Employee;
use App\Models\ManagedApp;
use App\Models\User;
use App\Services\AndroidProvisioningService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class AndroidHardeningGapsTest extends TestCase
{
    use RefreshDatabase;

    private const HTTPS = 'https://lab.example.test';
    private const BASE_OBSERVED = ['disable_camera' => false, 'block_unknown_sources' => false];

    private function setupManagedDevice(array $capabilities = []): array
    {
        config([
            'android_management.enabled' => true,
            'android_management.policies_enabled' => true,
            'android_management.enterprise_apps_enabled' => true,
            'android_management.experience_enabled' => true,
            'app.url' => self::HTTPS,
            'monitoring.android.apk_url' => self::HTTPS.'/downloads/device-agent.apk',
            'monitoring.android.signature_checksum' => str_repeat('a', 43),
        ]);
        $org = (string) Str::uuid();
        $admin = User::factory()->create(['role' => 'super_admin']);
        DB::table('android_management_organizations')->insert(['id' => $org, 'name' => 'QA Org']);
        DB::table('android_management_memberships')->insert(['organization_id' => $org, 'user_id' => $admin->id]);
        $employee = Employee::create([
            'employee_id' => 'HARD-'.Str::random(8),
            'name' => 'QA Employee',
            'email' => Str::random(8).'@example.test',
            'department' => 'QA',
            'designation' => 'Tester',
            'joining_date' => '2026-01-01',
            'status' => 'active',
        ]);
        $token = Str::random(40);
        $device = Device::factory()->create([
            'employee_id' => $employee->id,
            'platform' => 'android',
            'status' => 'enrolled',
            'api_token_hash' => hash('sha256', $token),
        ]);
        $enrollment = AndroidManagementEnrollment::create([
            'device_id' => $device->id,
            'organization_id' => $org,
            'state' => 'enrolled',
            'reported_at' => now(),
            'capabilities' => array_merge([
                'sdk_int' => 34,
                'device_owner' => true,
                'device_admin_active' => true,
                'usb_data_signaling' => false,
                'sensor_permission_grants' => true,
            ], $capabilities),
        ]);
        config(['android_management.trusted_signers.'.$org => [str_repeat('b', 64)]]);
        ManagedApp::create([
            'organization_id' => $org,
            'platform' => 'android',
            'name' => 'Kiosk Lab 1',
            'package_id' => 'org.example.kiosklab1',
            'version' => '1.0',
            'version_code' => 1,
            'download_url' => '/private',
            'sha256' => str_repeat('a', 64),
            'signer_sha256' => str_repeat('b', 64),
            'apk_path' => 'fixture.apk',
        ]);

        return [$admin, $org, $device, $enrollment, $token];
    }

    public function test_gap18_unsupported_usb_data_signaling_is_visible_and_never_marked_enforced(): void
    {
        [$admin, $org, $device, , $token] = $this->setupManagedDevice(['usb_data_signaling' => false]);
        $this->actingAs($admin);

        // Management detail page displays hardware unsupported capability clearly
        $this->get(self::HTTPS.route('admin.devices.android-management', $device, false))
            ->assertOk()
            ->assertSee('USB data signaling restriction')
            ->assertSee('Unsupported by device hardware');

        $policyId = $this->postJson(self::HTTPS."/admin/android-policy/{$org}/policies", [
            'name' => 'USB Policy',
            'settings' => self::BASE_OBSERVED + ['disable_usb_data' => true],
        ])->assertCreated()->json('id');

        $this->putJson(self::HTTPS."/admin/android-policy/{$org}/devices/{$device->id}/assignment", [
            'policy_id' => $policyId,
            'group_id' => null,
        ])->assertOk();

        $cmdId = $this->withToken($token)->postJson(self::HTTPS.'/api/v1/devices/android-policy/sync', ['protocol' => 3])
            ->assertOk()->json('command.id');

        // Even if a buggy client tried to report operation_failed=false with disable_usb_data=true,
        // backend rejects compliance when device capability reports usb_data_signaling=false.
        $this->withToken($token)->postJson(self::HTTPS."/api/v1/devices/android-policy/commands/{$cmdId}/result", [
            'operation_failed' => false,
            'observed' => self::BASE_OBSERVED + [
                'disable_screen_capture' => false,
                'disable_usb_data' => true,
                'restrict_bluetooth_config' => false,
                'restrict_wifi_config' => false,
                'restrict_app_install' => false,
                'restrict_app_uninstall' => false,
                'password_complexity' => 0,
                'max_screen_lock_seconds' => 0,
                'application_rules_applied' => true,
                'runtime_permissions_applied' => true,
                'kiosk_mode' => 'off',
            ],
        ])->assertNoContent();

        $this->actingAs($admin)->getJson(self::HTTPS."/admin/android-policy/{$org}/compliance")
            ->assertOk()
            ->assertJsonPath('data.0.status', 'noncompliant')
            ->assertJsonPath('data.0.capabilities.usb_data_signaling', false)
            ->assertJsonPath('data.0.usb_data_unsupported', true)
            ->assertJsonPath('data.0.last_result.errors.0', 'disable_usb_data:hardware_unsupported');

        // Compliance report page shows unsupported hardware warning
        $this->actingAs($admin)->get(self::HTTPS.route('admin.reports.android-compliance', ['organization_id' => $org], false))
            ->assertOk()
            ->assertSee('USB data restriction: Unsupported by hardware')
            ->assertSee('disable_usb_data:hardware_unsupported');
    }

    public function test_gap18_supported_usb_data_signaling_enforces_and_marks_compliant(): void
    {
        [$admin, $org, $device, , $token] = $this->setupManagedDevice(['usb_data_signaling' => true]);
        $this->actingAs($admin);

        $policyId = $this->postJson(self::HTTPS."/admin/android-policy/{$org}/policies", [
            'name' => 'USB Supported Policy',
            'settings' => self::BASE_OBSERVED + ['disable_usb_data' => true],
        ])->assertCreated()->json('id');

        $this->putJson(self::HTTPS."/admin/android-policy/{$org}/devices/{$device->id}/assignment", [
            'policy_id' => $policyId,
            'group_id' => null,
        ])->assertOk();

        $cmdId = $this->withToken($token)->postJson(self::HTTPS.'/api/v1/devices/android-policy/sync', ['protocol' => 3])
            ->assertOk()->json('command.id');

        $this->withToken($token)->postJson(self::HTTPS."/api/v1/devices/android-policy/commands/{$cmdId}/result", [
            'operation_failed' => false,
            'observed' => self::BASE_OBSERVED + [
                'disable_screen_capture' => false,
                'disable_usb_data' => true,
                'restrict_bluetooth_config' => false,
                'restrict_wifi_config' => false,
                'restrict_app_install' => false,
                'restrict_app_uninstall' => false,
                'password_complexity' => 0,
                'max_screen_lock_seconds' => 0,
                'application_rules_applied' => true,
                'runtime_permissions_applied' => true,
                'kiosk_mode' => 'off',
            ],
        ])->assertNoContent();

        $this->actingAs($admin)->getJson(self::HTTPS."/admin/android-policy/{$org}/compliance")
            ->assertOk()
            ->assertJsonPath('data.0.status', 'compliant')
            ->assertJsonPath('data.0.capabilities.usb_data_signaling', true)
            ->assertJsonPath('data.0.usb_data_unsupported', false);
    }

    public function test_gap19_kiosk_waiting_for_unlock_reports_truthfully_and_retries_safely_on_unlock(): void
    {
        [$admin, $org, $device, , $token] = $this->setupManagedDevice();
        $this->actingAs($admin);

        $policyId = $this->postJson(self::HTTPS."/admin/android-policy/{$org}/policies", [
            'name' => 'Kiosk Pin Lock Test',
            'settings' => self::BASE_OBSERVED + [
                'kiosk' => ['mode' => 'single', 'packages' => ['org.example.kiosklab1'], 'features' => ['system_info']],
            ],
        ])->assertCreated()->json('id');

        $this->putJson(self::HTTPS."/admin/android-policy/{$org}/devices/{$device->id}/assignment", [
            'policy_id' => $policyId,
            'group_id' => null,
        ])->assertOk();

        $this->postJson(self::HTTPS."/admin/android-policy/{$org}/devices/{$device->id}/kiosk-recovery")->assertOk();

        $cmd1 = $this->withToken($token)->postJson(self::HTTPS.'/api/v1/devices/android-policy/sync', ['protocol' => 3])
            ->assertOk()->json('command.id');

        // Device reports secure keyguard locked -> waiting_for_unlock
        $this->withToken($token)->postJson(self::HTTPS."/api/v1/devices/android-policy/commands/{$cmd1}/result", [
            'operation_failed' => true,
            'observed' => self::BASE_OBSERVED + [
                'disable_screen_capture' => false,
                'disable_usb_data' => false,
                'restrict_bluetooth_config' => false,
                'restrict_wifi_config' => false,
                'restrict_app_install' => false,
                'restrict_app_uninstall' => false,
                'password_complexity' => 0,
                'max_screen_lock_seconds' => 0,
                'application_rules_applied' => true,
                'runtime_permissions_applied' => true,
                'kiosk_mode' => 'off',
            ],
            'experience_errors' => ['kiosk:waiting_for_unlock'],
        ])->assertNoContent();

        $this->actingAs($admin)->getJson(self::HTTPS."/admin/android-policy/{$org}/compliance")
            ->assertOk()
            ->assertJsonPath('data.0.status', 'waiting_for_unlock')
            ->assertJsonPath('data.0.kiosk_enforcement.status', 'waiting_for_device_unlock')
            ->assertJsonPath('data.0.kiosk_enforcement.mode', null);

        // Travel 6 seconds forward -> device unlocks and wakes sync -> server re-issues command cleanly
        $this->travel(6)->seconds();
        $cmd2 = $this->withToken($token)->postJson(self::HTTPS.'/api/v1/devices/android-policy/sync', ['protocol' => 3])
            ->assertOk()->json('command.id');
        $this->assertNotNull($cmd2);
        $this->assertNotSame($cmd1, $cmd2);

        // Device confirms Lock Task after unlock
        $this->withToken($token)->postJson(self::HTTPS."/api/v1/devices/android-policy/commands/{$cmd2}/result", [
            'operation_failed' => false,
            'observed' => self::BASE_OBSERVED + [
                'disable_screen_capture' => false,
                'disable_usb_data' => false,
                'restrict_bluetooth_config' => false,
                'restrict_wifi_config' => false,
                'restrict_app_install' => false,
                'restrict_app_uninstall' => false,
                'password_complexity' => 0,
                'max_screen_lock_seconds' => 0,
                'application_rules_applied' => true,
                'runtime_permissions_applied' => true,
                'kiosk_mode' => 'single',
            ],
        ])->assertNoContent();

        $this->actingAs($admin)->getJson(self::HTTPS."/admin/android-policy/{$org}/compliance")
            ->assertOk()
            ->assertJsonPath('data.0.status', 'compliant')
            ->assertJsonPath('data.0.kiosk_enforcement.status', 'confirmed')
            ->assertJsonPath('data.0.kiosk_enforcement.mode', 'single');
    }

    public function test_gap19_deactivation_while_waiting_for_unlock_overrides_waiting_status(): void
    {
        [$admin, $org, $device, , $token] = $this->setupManagedDevice();
        $this->actingAs($admin);

        $policyId = $this->postJson(self::HTTPS."/admin/android-policy/{$org}/policies", [
            'name' => 'Kiosk Cancel Test',
            'settings' => self::BASE_OBSERVED + [
                'kiosk' => ['mode' => 'single', 'packages' => ['org.example.kiosklab1'], 'features' => []],
            ],
        ])->assertCreated()->json('id');

        $this->putJson(self::HTTPS."/admin/android-policy/{$org}/devices/{$device->id}/assignment", [
            'policy_id' => $policyId,
            'group_id' => null,
        ])->assertOk();

        $this->postJson(self::HTTPS."/admin/android-policy/{$org}/devices/{$device->id}/kiosk-recovery")->assertOk();
        $cmd1 = $this->withToken($token)->postJson(self::HTTPS.'/api/v1/devices/android-policy/sync', ['protocol' => 3])
            ->assertOk()->json('command.id');

        $this->withToken($token)->postJson(self::HTTPS."/api/v1/devices/android-policy/commands/{$cmd1}/result", [
            'operation_failed' => true,
            'observed' => self::BASE_OBSERVED + [
                'disable_screen_capture' => false, 'disable_usb_data' => false,
                'restrict_bluetooth_config' => false, 'restrict_wifi_config' => false,
                'restrict_app_install' => false, 'restrict_app_uninstall' => false,
                'password_complexity' => 0, 'max_screen_lock_seconds' => 0,
                'application_rules_applied' => true, 'runtime_permissions_applied' => true,
                'kiosk_mode' => 'off',
            ],
            'experience_errors' => ['kiosk:waiting_for_unlock'],
        ])->assertNoContent();

        // Admin deactivates kiosk while device is still locked
        $this->actingAs($admin)->postJson(self::HTTPS."/admin/android-policy/{$org}/devices/{$device->id}/kiosk-deactivate")
            ->assertStatus(202);

        $this->actingAs($admin)->getJson(self::HTTPS."/admin/android-policy/{$org}/compliance")
            ->assertOk()
            ->assertJsonPath('data.0.status', 'kiosk_deactivation_pending')
            ->assertJsonPath('data.0.kiosk_enforcement.status', 'deactivation_pending');

        // Next sync must deliver null kiosk authorization so device does NOT enter kiosk after unlock
        $this->travel(6)->seconds();
        $this->withToken($token)->postJson(self::HTTPS.'/api/v1/devices/android-policy/sync', ['protocol' => 3])
            ->assertOk()
            ->assertJsonPath('kiosk_authorization', null);
    }

    public function test_configurable_corporate_package_validation_in_provisioning_service(): void
    {
        config([
            'app.url' => self::HTTPS,
            'monitoring.android.apk_url' => self::HTTPS.'/downloads/agent.apk',
            'monitoring.android.signature_checksum' => str_repeat('a', 43),
            'monitoring.android.package' => 'org.corp.deviceagent',
        ]);
        $service = app(AndroidProvisioningService::class);
        $this->assertSame([], $service->readinessIssues(true));
        $payload = $service->payload('DPC-'.str_repeat('x', 48));
        $this->assertSame('org.corp.deviceagent/.AdminReceiver', $payload['android.app.extra.PROVISIONING_DEVICE_ADMIN_COMPONENT_NAME']);

        config(['monitoring.android.package' => 'invalid package']);
        $this->assertNotEmpty($service->readinessIssues(true));
    }
}
