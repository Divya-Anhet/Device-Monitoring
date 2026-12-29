<?php

namespace Tests\Feature;

use App\Models\AndroidManagementEnrollment;
use App\Models\Device;
use App\Models\DeviceCommand;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class AndroidPolicyTest extends TestCase
{
    use RefreshDatabase;

    private const API = 'https://dpc.example.test/api/v1/devices';

    private const ENABLED = ['disable_camera' => true, 'block_unknown_sources' => true];

    protected function setUp(): void
    {
        parent::setUp();
        config(['android_management.enabled' => true, 'android_management.policies_enabled' => true]);
    }

    private function tenant(): array
    {
        $org = (string) Str::uuid();
        $admin = User::factory()->create(['role' => 'super_admin']);
        DB::table('android_management_organizations')->insert(['id' => $org, 'name' => $org]);
        DB::table('android_management_memberships')->insert(['organization_id' => $org, 'user_id' => $admin->id]);
        $token = Str::random(40);
        $employee = Employee::create([
            'employee_id' => 'POLICY-'.Str::random(12), 'name' => 'Policy Test Employee',
            'department' => 'QA', 'designation' => 'Tester', 'joining_date' => '2026-01-01',
            'email' => Str::random(12).'@example.test', 'status' => 'active',
        ]);
        $device = Device::factory()->create([
            'employee_id' => $employee->id, 'status' => 'enrolled', 'platform' => 'android',
            'api_token_hash' => hash('sha256', $token),
        ]);
        $enrollment = AndroidManagementEnrollment::create([
            'device_id' => $device->id, 'organization_id' => $org, 'state' => 'enrolled',
            'identity_hash' => hash('sha256', $org), 'reported_at' => now(),
            'capabilities' => ['sdk_int' => 34, 'device_owner' => true, 'device_admin_active' => true],
        ]);

        return [$admin, 'https://dpc.example.test/admin/android-policy/'.$org, $device->id, $token, $enrollment];
    }

    private function publish(string $adminUrl, array $settings = self::ENABLED): int
    {
        return $this->postJson($adminUrl.'/policies', ['name' => 'Lab restrictions', 'settings' => $settings])
            ->assertCreated()->assertJsonPath('version', 1)->json('id');
    }

    public function test_dashboard_loads_versioned_policy_forms_and_displays_stale_edit_feedback(): void
    {
        [$admin, $url, , , $enrollment] = $this->tenant();
        config(['android_management.enterprise_apps_enabled' => true, 'android_management.experience_enabled' => true]);
        $this->actingAs($admin);
        $policy = $this->publish($url);
        $dashboard = 'https://dpc.example.test/admin/android-apps/'.$enrollment->organization_id.'?policy='.$policy;
        $this->get($dashboard)->assertOk()
            ->assertSee('Editing version 1')
            ->assertSee('Policy version history')
            ->assertSee('Policy command history');
        $edit = $url.'/policies/'.$policy;
        $this->from($dashboard)->put($edit, [
            'catalog_form' => 1, 'expected_version' => 1, 'name' => 'Fresh version',
            'settings' => self::ENABLED + ['disable_screen_capture' => true],
        ])->assertRedirect($dashboard);
        $this->assertDatabaseHas('android_policies', ['id' => $policy, 'name' => 'Fresh version']);
        $this->assertDatabaseHas('android_policy_versions', ['policy_id' => $policy, 'version' => 2]);
        $settings = DB::table('android_policy_versions')->where('policy_id', $policy)->where('version', 2)->value('settings');
        $this->assertTrue(json_decode($settings, true, flags: JSON_THROW_ON_ERROR)['disable_screen_capture']);
        $this->from($dashboard)->put($edit, [
            'catalog_form' => 1, 'expected_version' => 1, 'name' => 'Old form', 'settings' => self::ENABLED,
        ])->assertSessionHasErrors(['expected_version']);
        $this->get($dashboard)->assertOk()->assertSee('Editing version 2')->assertSee('Restore version 1');
        $this->assertDatabaseCount('android_policy_versions', 2);
    }

    public function test_stale_edits_and_rollbacks_cannot_overwrite_newer_versions(): void
    {
        [$admin, $url, $device, , $enrollment] = $this->tenant();
        $secondAdmin = User::factory()->create(['role' => 'super_admin']);
        DB::table('android_management_memberships')->insert(['organization_id' => $enrollment->organization_id, 'user_id' => $secondAdmin->id]);
        $this->actingAs($admin);
        $policy = $this->publish($url);
        $this->putJson($url."/devices/$device/assignment", ['policy_id' => $policy, 'group_id' => null])->assertOk();
        $edit = $url."/policies/$policy";
        $this->putJson($edit, ['name' => 'First administrator', 'settings' => self::ENABLED, 'expected_version' => 1])->assertJsonPath('version', 2);
        $this->actingAs($secondAdmin)->putJson($edit, ['name' => 'Stale change', 'settings' => self::ENABLED, 'expected_version' => 1])
            ->assertConflict()->assertJsonPath('message', 'This policy changed. Reload and review version 2 before publishing.');
        $this->postJson($edit.'/rollback', ['version' => 1, 'expected_version' => 1])->assertConflict();
        $this->assertDatabaseCount('android_policy_versions', 2);
        $this->assertDatabaseHas('android_policies', ['id' => $policy, 'name' => 'First administrator']);
        $this->getJson($url.'/compliance')->assertJsonPath('data.0.desired_version', 2);
        $this->postJson($edit.'/rollback', ['version' => 1, 'expected_version' => 2])->assertJsonPath('version', 3);
        $this->assertDatabaseHas('android_policy_versions', ['policy_id' => $policy, 'version' => 3, 'restored_from_version' => 1]);
    }

    public function test_group_delivery_direct_override_rollback_and_removal(): void
    {
        [$admin, $url, $device, $token] = $this->tenant();
        $this->actingAs($admin);
        $policy = $this->publish($url);
        $group = $this->postJson($url.'/groups', ['name' => 'Pilot'])->assertCreated()->json('id');
        $this->putJson($url."/groups/$group/assignment", ['policy_id' => $policy])->assertOk();
        $this->putJson($url."/devices/$device/assignment", ['policy_id' => null, 'group_id' => $group])->assertOk();
        $this->getJson($url.'/compliance')->assertJsonPath('data.0.status', 'pending');

        $this->withToken($token);
        $first = $this->postJson(self::API.'/android-policy/sync')->assertOk()
            ->assertJsonPath('command.settings.disable_camera', true)->json('command.id');
        $this->postJson(self::API.'/android-policy/sync')->assertJsonPath('command.id', $first);
        $this->postJson(self::API."/commands/$first/result", ['status' => 'success'])->assertNotFound();
        $this->getJson($url.'/compliance')->assertJsonPath('data.0.status', 'dispatched');
        $report = ['operation_failed' => false, 'observed' => self::ENABLED];
        $this->postJson(self::API."/android-policy/commands/$first/result", $report)->assertNoContent();
        $this->postJson(self::API."/android-policy/commands/$first/result", $report)->assertNoContent();
        $this->getJson($url.'/compliance')->assertJsonPath('data.0.status', 'compliant');
        $this->assertDatabaseCount('device_commands', 1);

        $defaults = ['disable_camera' => false, 'block_unknown_sources' => false];
        $direct = $this->publish($url, $defaults);
        $this->putJson($url."/devices/$device/assignment", ['policy_id' => $direct, 'group_id' => $group])->assertOk();
        $next = $this->postJson(self::API.'/android-policy/sync')->assertJsonPath('command.settings.disable_camera', false)->json('command.id');
        $this->postJson(self::API."/android-policy/commands/$first/result", $report)->assertConflict();
        $this->putJson($url."/policies/$direct", ['name' => 'Updated', 'expected_version' => 1, 'settings' => self::ENABLED])->assertJsonPath('version', 2);
        $this->postJson($url."/policies/$direct/rollback", ['version' => 1, 'expected_version' => 2])->assertOk()->assertJsonPath('version', 3);
        $this->getJson($url."/policies/$direct/versions")->assertJsonPath('data.1.settings.disable_camera', true);
        $this->postJson(self::API.'/android-policy/sync')->assertJsonPath('command.version', 3);
        $this->postJson(self::API."/android-policy/commands/$next/result", $report)->assertConflict();
        $this->putJson($url."/devices/$device/assignment", ['policy_id' => null, 'group_id' => null])->assertOk();
        $this->postJson(self::API.'/android-policy/sync')->assertJsonPath('command.version', null)
            ->assertJsonPath('command.settings.block_unknown_sources', false);
    }

    public function test_api_isolation_https_capabilities_and_failed_recovery(): void
    {
        [$admin, $url, $device, $token, $enrollment] = $this->tenant();
        [$other, $otherUrl, $otherDevice, $otherToken] = $this->tenant();
        $this->actingAs($admin);
        $policy = $this->publish($url);
        $this->actingAs($other)->getJson($url)->assertNotFound();
        $this->putJson($otherUrl."/devices/$otherDevice/assignment", ['policy_id' => $policy, 'group_id' => null])->assertNotFound();
        $this->actingAs($admin)->getJson(str_replace('https:', 'http:', $url))->assertForbidden();
        $assignment = ['policy_id' => $policy, 'group_id' => null];
        $enrollment->update(['state' => 'owner_lost']);
        $this->putJson($url."/devices/$device/assignment", $assignment)->assertUnprocessable();
        $enrollment->update(['state' => 'enrolled', 'reported_at' => now()->subMinutes(6)]);
        $this->putJson($url."/devices/$device/assignment", $assignment)->assertOk();
        $this->getJson($url.'/compliance')->assertJsonPath('data.0.status', 'offline');
        $this->withToken($token)->postJson(self::API.'/android-policy/sync')->assertForbidden();
        $enrollment->update(['reported_at' => now()]);
        $command = $this->postJson(self::API.'/android-policy/sync')->assertOk()->json('command.id');
        $report = ['operation_failed' => true, 'observed' => ['disable_camera' => null, 'block_unknown_sources' => true]];
        $this->withToken($otherToken)->postJson(self::API."/android-policy/commands/$command/result", $report)->assertNotFound();
        $this->withToken($token)->postJson(self::API."/android-policy/commands/$command/result", $report)->assertNoContent();
        $this->assertSame('failed', DeviceCommand::findOrFail($command)->status);
        $this->getJson($url.'/compliance')->assertJsonPath('data.0.status', 'noncompliant');
        $this->postJson($url."/devices/$device/retry")->assertAccepted()->assertJsonPath('status', 'pending');
        config(['android_management.policies_enabled' => false]);
        $this->postJson(self::API.'/android-policy/sync')->assertNotFound();
    }
}

