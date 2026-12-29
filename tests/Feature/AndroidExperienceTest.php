<?php

namespace Tests\Feature;

use App\Models\AndroidManagementEnrollment;
use App\Models\Device;
use App\Models\DeviceCommand;
use App\Models\Employee;
use App\Models\ManagedApp;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class AndroidExperienceTest extends TestCase
{
    use RefreshDatabase;

    private const HTTPS = 'https://lab.example.test';
    private const OBSERVED = ['disable_camera' => false, 'block_unknown_sources' => false];

    private function setupOrg(): array
    {
        config([
            'android_management.enabled' => true, 'android_management.policies_enabled' => true,
            'android_management.enterprise_apps_enabled' => true, 'android_management.experience_enabled' => true,
        ]);
        $org = (string) Str::uuid();
        $admin = User::factory()->create(['role' => 'super_admin']);
        DB::table('android_management_organizations')->insert(['id' => $org, 'name' => $org]);
        DB::table('android_management_memberships')->insert(['organization_id' => $org, 'user_id' => $admin->id]);
        $employee = Employee::create([
            'employee_id' => 'KIOSK-'.Str::random(10), 'name' => 'Lab Employee', 'email' => Str::random(10).'@example.test',
            'department' => 'Test', 'designation' => 'Tester', 'joining_date' => '2026-01-01', 'status' => 'active',
        ]);
        $token = Str::random(40);
        $device = Device::factory()->create([
            'employee_id' => $employee->id, 'platform' => 'android', 'status' => 'enrolled', 'api_token_hash' => hash('sha256', $token),
        ]);
        AndroidManagementEnrollment::create([
            'device_id' => $device->id, 'organization_id' => $org, 'state' => 'enrolled', 'reported_at' => now(),
            'capabilities' => ['sdk_int' => 34, 'device_owner' => true, 'device_admin_active' => true],
        ]);
        config(['android_management.trusted_signers.'.$org => [str_repeat('b', 64)]]);
        foreach (['org.example.kiosk', 'org.example.second'] as $pkg) {
            ManagedApp::create([
                'organization_id' => $org, 'platform' => 'android', 'name' => $pkg, 'package_id' => $pkg,
                'version' => '1.0', 'version_code' => 1, 'download_url' => '/private',
                'sha256' => str_repeat('a', 64), 'signer_sha256' => str_repeat('b', 64), 'apk_path' => 'fixture.apk',
            ]);
        }

        return [$admin, self::HTTPS.'/admin/android-policy/'.$org, $device, $token];
    }

    public function test_validates_app_scope_permission_types_and_policy_conflicts(): void
    {
        [$admin, $base] = $this->setupOrg();
        $this->actingAs($admin);
        $grant = ['package' => 'org.example.kiosk', 'permission' => 'CAMERA', 'state' => 'grant'];
        $send = fn ($settings) => $this->postJson($base.'/policies', ['name' => 'Lab', 'settings' => $settings + self::OBSERVED]);
        $send(['disable_camera' => true, 'runtime_permissions' => [$grant]])->assertUnprocessable();
        $send(['runtime_permissions' => [array_replace($grant, ['permission' => 'WRITE_SECURE_SETTINGS'])]])->assertUnprocessable();
        $send(['runtime_permissions' => [array_replace($grant, ['package' => 'org.foreign.app'])]])->assertUnprocessable();
        $send(['runtime_permissions' => [$grant, $grant]])->assertUnprocessable();
        $kiosk = ['mode' => 'single', 'packages' => ['org.example.kiosk'], 'features' => []];
        $send(['kiosk' => $kiosk, 'app_mode' => 'blocklist', 'app_packages' => ['org.example.kiosk']])->assertUnprocessable();
        $send(['kiosk' => array_replace($kiosk, ['features' => ['overview']])])->assertUnprocessable();
        $send(['kiosk' => $kiosk, 'runtime_permissions' => [$grant]])->assertCreated();
    }

    public function test_scoped_signer_revocation_blocks_legacy_kiosk_and_grants_after_policy_restore(): void
    {
        [$admin, $base, $device, $token] = $this->setupOrg();
        [$foreign] = $this->setupOrg();
        $organization = basename($base);
        $signerUrl = self::HTTPS.'/admin/android-apps/'.$organization.'/signers';
        $settings = self::OBSERVED + [
            'kiosk' => ['mode' => 'single', 'packages' => ['org.example.kiosk'], 'features' => []],
            'runtime_permissions' => [['package' => 'org.example.kiosk', 'permission' => 'CAMERA', 'state' => 'grant']],
        ];
        $this->actingAs($admin);
        $id = $this->postJson($base.'/policies', ['name' => 'QA', 'settings' => $settings])->assertCreated()->json('id');
        $this->putJson($base."/devices/{$device->id}/assignment", ['policy_id' => $id, 'group_id' => null])->assertOk();
        $recoveryPath = $base."/devices/{$device->id}/kiosk-recovery";
        $this->postJson($recoveryPath)->assertOk();
        $sync = self::HTTPS.'/api/v1/devices/android-policy/sync';
        $protocol = ['protocol' => 3, 'installed_kiosk' => true, 'kiosk_continuity' => true];
        $this->withToken($token)->postJson($sync, $protocol)
            ->assertJsonPath('kiosk_authorization.lease_seconds', 1800)
            ->assertJsonPath('command.settings.runtime_permissions.0.signer', str_repeat('b', 64));
        $decision = ['fingerprint' => str_repeat('b', 64), 'approved' => false, 'reason' => 'QA rotation'];
        $this->actingAs($foreign)->postJson($signerUrl, $decision + ['confirm' => 'yes'])->assertNotFound();
        $this->actingAs($admin)->postJson($signerUrl, $decision)->assertUnprocessable();
        $this->postJson($signerUrl, $decision + ['confirm' => 'yes'])->assertOk();
        $this->assertDatabaseHas('audit_logs', ['action' => 'android_app.signer_revoked', 'user_id' => $admin->id]);
        $this->postJson($base."/policies/$id/rollback", ['version' => 1, 'expected_version' => 1])->assertOk();
        $this->postJson($sync, $protocol)->assertJsonPath('kiosk_authorization', null)
            ->assertJsonPath('command.settings.runtime_permissions', [])
            ->assertJsonPath('command.settings.trust_failures.0', 'org.example.kiosk');
    }

    public function test_kiosk_recovery_is_device_scoped_revocable_and_expires(): void
    {
        [$admin, $base, $device, $token] = $this->setupOrg();
        [$foreign] = $this->setupOrg();
        $prefix = self::HTTPS.'/api/v1/devices/android-policy';
        $this->actingAs($admin);
        $kiosk = ['mode' => 'multi', 'packages' => ['org.example.kiosk', 'org.example.second'], 'features' => ['overview']];
        $policy = $this->postJson($base.'/policies', ['name' => 'Kiosk', 'settings' => ['kiosk' => $kiosk] + self::OBSERVED])
            ->assertCreated()->json('id');
        $group = $this->postJson($base.'/groups', ['name' => 'QA'])->assertCreated()->json('id');
        $this->putJson($base."/groups/$group/assignment", ['policy_id' => $policy])->assertOk();
        $this->putJson($base."/devices/{$device->id}/assignment", ['policy_id' => null, 'group_id' => $group])->assertOk();
        $path = $base."/devices/{$device->id}/kiosk-recovery";
        $this->actingAs($foreign)->postJson($path)->assertNotFound();
        $this->actingAs($admin)->withToken($token)->postJson($prefix.'/sync', ['protocol' => 3])->assertJsonPath('kiosk_authorization', null);
        $code = $this->postJson($path)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json('recovery_code');
        $hash = hash('sha256', $code);
        $synced = $this->postJson($prefix.'/sync', ['protocol' => 3])->assertOk()
            ->assertJsonPath('kiosk_authorization.recovery_hash', $hash)
            ->assertJsonPath('command.settings.kiosk.mode', 'multi');
        $command = DeviceCommand::findOrFail($synced->json('command.id'));
        $this->assertStringNotContainsString($hash, json_encode($command->payload));
        $this->postJson($base."/devices/{$device->id}/kiosk-deactivate")->assertAccepted();
        $this->postJson($prefix.'/sync', ['protocol' => 3])->assertJsonPath('kiosk_authorization', null);
        $this->getJson($base.'/compliance')->assertJsonPath('data.0.status', 'kiosk_deactivation_pending');
        $this->postJson($prefix.'/kiosk-exit', ['version_id' => $synced->json('command.version_id'), 'reason' => 'lease_expired'])->assertNoContent();
        $this->getJson($base.'/compliance')->assertJsonPath('data.0.status', 'kiosk_exited');
        $this->putJson($base."/policies/$policy", ['name' => 'Kiosk 2', 'expected_version' => 1, 'settings' => ['kiosk' => $kiosk] + self::OBSERVED])->assertOk();
        $this->postJson($prefix.'/sync', ['protocol' => 3])->assertJsonPath('kiosk_authorization.lease_seconds', 300);
        $this->travel(25)->hours();
        $this->postJson($prefix.'/sync', ['protocol' => 3])->assertForbidden();
        AndroidManagementEnrollment::findOrFail($device->id)->update(['reported_at' => now()]);
        $this->postJson($prefix.'/sync', ['protocol' => 3])->assertJsonPath('kiosk_authorization', null);
    }
}

