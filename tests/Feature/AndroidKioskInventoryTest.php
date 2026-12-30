<?php

namespace Tests\Feature;

use App\Models\AndroidManagementEnrollment;
use App\Models\Device;
use App\Models\ManagedApp;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class AndroidKioskInventoryTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'https://kiosk.example.test';
    private const CALCULATOR = 'com.android.calculator2';
    private const CLOCK = 'com.android.deskclock';
    private const CATALOG = 'org.example.kiosk.catalog';

    private function organization(): array
    {
        config([
            'android_management.enabled' => true, 'android_management.policies_enabled' => true,
            'android_management.enterprise_apps_enabled' => true, 'android_management.experience_enabled' => true,
        ]);
        $org = (string) Str::uuid();
        $admin = User::factory()->create(['role' => 'super_admin']);
        DB::table('android_management_organizations')->insert(['id' => $org, 'name' => 'Kiosk QA '.Str::substr($org, 0, 8)]);
        DB::table('android_management_memberships')->insert(['organization_id' => $org, 'user_id' => $admin->id]);

        return [$admin, $org, self::HOST.'/admin/android-policy/'.$org];
    }

    private function device(string $org): array
    {
        $token = Str::random(40);
        $device = Device::factory()->create(['platform' => 'android', 'status' => 'enrolled', 'api_token_hash' => hash('sha256', $token)]);
        AndroidManagementEnrollment::create(['device_id' => $device->id, 'organization_id' => $org, 'state' => 'enrolled',
            'reported_at' => now(), 'capabilities' => ['sdk_int' => 34, 'device_owner' => true, 'device_admin_active' => true]]);

        return [$device, $token];
    }

    private function app(string $package, bool $eligible = true, string $signer = 'a'): array
    {
        return ['name' => $package, 'package_id' => $package, 'version' => '1.0', 'version_code' => 1,
            'kiosk_identity' => ['signer' => str_repeat($signer, 64), 'eligible' => $eligible, 'system' => str_starts_with($package, 'com.android.')]];
    }

    private function inventory(string $token, array $applications): void
    {
        $this->withToken($token)->postJson(self::HOST.'/api/v1/devices/applications', ['applications' => $applications])->assertOk();
    }

    private function publish(string $base, array $all, array $installed, array $target, ?string $mode = null)
    {
        return $this->postJson($base.'/policies', $target + ['name' => 'Kiosk QA', 'kiosk_installed' => $installed,
            'settings' => ['disable_camera' => false, 'block_unknown_sources' => false,
                'kiosk' => ['mode' => $mode ?? (count($all) === 1 ? 'single' : 'multi'), 'packages' => $all, 'features' => []]]]);
    }

    public function test_installed_app_is_explicitly_pinned_without_catalog_and_old_agent_gets_no_lease(): void
    {
        [$admin, $org, $base] = $this->organization();
        [$device, $token] = $this->device($org);
        $this->inventory($token, [$this->app(self::CALCULATOR)]);
        $this->actingAs($admin)->get(self::HOST.'/admin/android-apps/'.$org.'?kiosk_target=device:'.$device->id)
            ->assertOk()->assertSee('Installed inventory')->assertSee(self::CALCULATOR);
        $policy = $this->publish($base, [self::CALCULATOR], [self::CALCULATOR], ['kiosk_inventory_device' => $device->id])
            ->assertCreated()->json('id');
        $this->assertDatabaseCount('managed_apps', 0);
        $this->putJson($base."/devices/{$device->id}/assignment", ['policy_id' => $policy, 'group_id' => null])->assertOk();
        $this->postJson($base."/devices/{$device->id}/kiosk-recovery")->assertOk();
        $sync = self::HOST.'/api/v1/devices/android-policy/sync';
        $this->withToken($token)->postJson($sync, ['protocol' => 3])->assertOk()->assertJsonPath('command', null)->assertJsonPath('kiosk_authorization', null)
            ->assertJsonPath('kiosk_compatibility', 'agent_update_required');
        $this->postJson($sync, ['protocol' => 3, 'installed_kiosk' => true])->assertOk()
            ->assertJsonPath('command.settings.kiosk.packages.0.source', 'installed')
            ->assertJsonPath('command.settings.kiosk.packages.0.availability', 'ready')
            ->assertJsonPath('kiosk_authorization.lease_seconds', 300);
        $this->inventory($token, [$this->app(self::CALCULATOR, signer: 'b')]);
        $this->postJson($sync, ['protocol' => 3, 'installed_kiosk' => true])->assertOk()
            ->assertJsonPath('command.settings.kiosk.packages.0.availability', 'application_identity_changed')
            ->assertJsonPath('kiosk_authorization', null);
        $this->getJson($base.'/compliance')->assertJsonPath('data.0.kiosk_enforcement.applications.0.source', 'installed');
    }

    public function test_mixed_selection_waits_for_catalog_identity_and_applies_group_targets_individually(): void
    {
        [$admin, $org, $base] = $this->organization();
        [$first, $token] = $this->device($org);
        [$second, $secondToken] = $this->device($org);
        $this->inventory($token, [$this->app(self::CALCULATOR), $this->app(self::CLOCK)]);
        $this->inventory($secondToken, [$this->app(self::CLOCK)]);
        ManagedApp::create(['organization_id' => $org, 'platform' => 'android', 'name' => 'Catalog QA',
            'package_id' => self::CATALOG, 'version' => '1.0', 'version_code' => 1, 'apk_path' => 'qa/approved.apk',
            'signer_sha256' => str_repeat('b', 64), 'sha256' => str_repeat('c', 64), 'download_url' => '/private']);
        config(['android_management.trusted_signers.'.$org => [str_repeat('b', 64)]]);
        $this->actingAs($admin);
        $group = $this->postJson($base.'/groups', ['name' => 'QA'])->assertCreated()->json('id');
        foreach ([$first, $second] as $device) {
            $this->putJson($base."/devices/{$device->id}/assignment", ['policy_id' => null, 'group_id' => $group])->assertOk();
        }
        $this->publish($base, [self::CALCULATOR, self::CATALOG], [self::CALCULATOR], ['kiosk_inventory_group' => $group])
            ->assertUnprocessable()->assertJsonValidationErrors('settings.kiosk');
        $policy = $this->publish($base, [self::CLOCK, self::CATALOG], [self::CLOCK], ['kiosk_inventory_group' => $group])
            ->assertCreated()->json('id');
        $this->putJson($base."/groups/$group/assignment", ['policy_id' => $policy])->assertOk();
        $this->postJson($base."/devices/{$first->id}/kiosk-recovery")->assertOk();
        $sync = self::HOST.'/api/v1/devices/android-policy/sync';
        $this->withToken($token)->postJson($sync, ['protocol' => 3, 'installed_kiosk' => true])->assertOk()
            ->assertJsonPath('command.settings.kiosk.packages.1.availability', 'deployment_required')
            ->assertJsonPath('kiosk_authorization', null);
        $this->inventory($token, [$this->app(self::CLOCK), $this->app(self::CATALOG, signer: 'b')]);
        $this->postJson($sync, ['protocol' => 3, 'installed_kiosk' => true])->assertOk()
            ->assertJsonPath('command.settings.kiosk.packages.1.source', 'catalog')
            ->assertJsonPath('command.settings.kiosk.packages.1.availability', 'ready')
            ->assertJsonPath('kiosk_authorization.lease_seconds', 300);
        $this->withToken($secondToken)->postJson($sync, ['protocol' => 3, 'installed_kiosk' => true])->assertOk()
            ->assertJsonPath('command.settings.kiosk.packages.1.availability', 'deployment_required')
            ->assertJsonPath('kiosk_authorization', null);
    }

    public function test_strict_app_rules_include_explicit_inventory_without_catalog_upload(): void
    {
        [$admin, $organization, $base] = $this->organization();
        [$device, $token] = $this->device($organization);
        $this->inventory($token, [$this->app('org.example.installed')]);
        $this->actingAs($admin);
        $policy = $this->postJson($base.'/policies', [
            'name' => 'Strict inventory', 'app_inventory_packages' => ['org.example.installed'],
            'app_inventory_device' => $device->id,
            'settings' => ['disable_camera' => false, 'block_unknown_sources' => false, 'app_mode' => 'strict_allowlist'],
        ])->assertCreated()->json('id');
        $this->assertDatabaseCount('managed_apps', 0);
        $this->putJson($base."/devices/{$device->id}/assignment", ['policy_id' => $policy, 'group_id' => null])->assertOk();
        $endpoint = self::HOST.'/api/v1/devices/android-policy/sync';
        $this->withToken($token)->postJson($endpoint, ['protocol' => 3])->assertJsonPath('command', null);
        $this->postJson($endpoint, ['protocol' => 3, 'installed_kiosk' => true])->assertOk()
            ->assertJsonPath('command.settings.app_inventory_policy.strict', true)
            ->assertJsonPath('command.settings.app_inventory_policy.installed.0.package', 'org.example.installed')
            ->assertJsonPath('command.settings.app_inventory_policy.installed.0.availability', 'ready');
        $this->inventory($token, [$this->app('org.example.installed', signer: 'b')]);
        $this->postJson($endpoint, ['protocol' => 3, 'installed_kiosk' => true])->assertOk()
            ->assertJsonPath('command.settings.app_inventory_policy.installed.0.availability', 'application_identity_changed');
    }

    public function test_device_refresh_waits_for_authenticated_inventory_and_never_fakes_freshness(): void
    {
        $this->freezeSecond();
        [$admin, $org, $base] = $this->organization();
        [$foreignAdmin, $foreignOrg] = $this->organization();
        [$device, $token] = $this->device($org);
        [$foreign, $foreignToken] = $this->device($foreignOrg);
        foreach ([$device, $foreign] as $candidate) {
            $management = AndroidManagementEnrollment::findOrFail($candidate->id);
            $management->update(['identity_hash' => hash('sha256', $candidate->device_uid),
                'capabilities' => $management->capabilities + ['inventory_refresh' => true]]);
        }
        $api = self::HOST.'/api/v1/devices';
        $url = self::HOST.'/admin/android-apps/'.$org;
        $refresh = $url."/devices/{$device->id}/inventory-refresh";
        $picker = $url.'?kiosk_target=device:'.$device->id;
        $this->inventory($token, [$this->app(self::CLOCK)]);
        $this->travel(31)->minutes();
        config(['app.dashboard_timezone' => 'Pacific/Auckland']);
        $this->actingAs($foreignAdmin)->postJson($refresh)->assertNotFound();
        $this->actingAs($admin)->postJson($url."/devices/{$foreign->id}/inventory-refresh")->assertNotFound();
        $this->get($picker)->assertOk()->assertSee('Stale inventory')->assertSee('Offline');
        $this->postJson($refresh)->assertAccepted();
        $pending = AndroidManagementEnrollment::findOrFail($device->id);
        $id = $pending->inventory_refresh_id;
        $this->postJson($refresh)->assertAccepted();
        $this->assertSame($id, $pending->fresh()->inventory_refresh_id);
        $this->assertTrue($pending->inventory_synced_at->lt(now()->subMinutes(30)));
        $this->get($picker)->assertOk()->assertSee('Waiting for it to reconnect');
        $target = ['kiosk_inventory_device' => $device->id];
        $this->publish($base, [self::CLOCK], [self::CLOCK], $target)->assertUnprocessable();

        $beat = ['inventory_refresh_supported' => true, 'android_management' => [
            'protocol' => 1, 'sdk_int' => 34, 'agent_version' => '1.0.8', 'device_owner' => true,
            'device_admin_active' => true, 'usb_data_signaling' => false, 'sensor_permission_grants' => true,
        ]];
        $this->withToken($foreignToken)->postJson($api.'/heartbeat', $beat)->assertOk()
            ->assertJsonMissingPath('android_management.inventory_refresh_id');
        $this->withToken($foreignToken)->postJson($api.'/applications', ['inventory_refresh_id' => $id, 'applications' => [$this->app(self::CLOCK)]])->assertOk();
        $this->assertNull($pending->fresh()->inventory_refresh_completed_at);
        $this->withToken($token)->postJson($api.'/heartbeat', $beat)->assertOk()
            ->assertJsonPath('android_management.inventory_refresh_id', $id);
        $this->postJson($api.'/applications', ['inventory_refresh_id' => $id, 'applications' => [['name' => null]]])->assertUnprocessable();
        $this->assertNull($pending->fresh()->inventory_refresh_completed_at);

        $this->postJson($api.'/applications', ['inventory_refresh_id' => $id, 'applications' => [$this->app(self::CLOCK), $this->app(self::CALCULATOR)]])
            ->assertOk();
        $this->assertTrue($pending->fresh()->inventory_refresh_completed_at->eq(now()));
        $this->postJson($api.'/heartbeat', $beat)->assertOk()->assertJsonMissingPath('android_management.inventory_refresh_id');
        $this->get($picker)->assertOk()->assertSee('Refresh completed')->assertSee('1/1 installed');
        $this->publish($base, [self::CLOCK], [self::CLOCK], $target)->assertCreated();
        $this->publish($base, [self::CLOCK, self::CALCULATOR], [self::CLOCK, self::CALCULATOR], $target)->assertCreated();

        $this->postJson($refresh)->assertAccepted();
        $this->travel(6)->minutes();
        $this->postJson($api.'/heartbeat', $beat)->assertOk()->assertJsonMissingPath('android_management.inventory_refresh_id');
        $this->get($picker)->assertOk()->assertSee('Refresh expired');
        $this->inventory($token, [['name' => 'Clock', 'package_id' => self::CLOCK, 'version_code' => 1]]);
        $this->publish($base, [self::CLOCK], [self::CLOCK], $target)->assertUnprocessable();
    }

    public function test_invalid_stale_protected_foreign_and_disabled_inventory_is_rejected(): void
    {
        [$admin, $org, $base] = $this->organization();
        [, $foreignOrg] = $this->organization();
        [$device, $token] = $this->device($org);
        [$foreign] = $this->device($foreignOrg);
        $this->inventory($token, [$this->app(self::CALCULATOR), $this->app(self::CLOCK, false), $this->app('com.android.settings')]);
        $this->actingAs($admin);
        $target = ['kiosk_inventory_device' => $device->id];
        foreach (['invalid', 'org.unknown.app', 'com.android.settings', self::CLOCK] as $package) {
            $this->publish($base, [$package], [$package], $target)->assertUnprocessable();
        }
        $this->publish($base, [], [], $target, 'single')->assertUnprocessable();
        $this->publish($base, [self::CALCULATOR, self::CLOCK], [self::CALCULATOR, self::CLOCK], $target, 'single')->assertUnprocessable();
        $this->publish($base, [self::CALCULATOR, self::CALCULATOR], [self::CALCULATOR], $target)->assertUnprocessable();
        $this->publish($base, [self::CALCULATOR], [self::CALCULATOR], ['kiosk_inventory_device' => $foreign->id])->assertNotFound();
        DB::table('device_installed_applications')->where('device_id', $device->id)->update(['updated_at' => now()->subMinutes(31)]);
        $this->publish($base, [self::CALCULATOR], [self::CALCULATOR], $target)->assertUnprocessable();
        $this->inventory($token, [$this->app(self::CALCULATOR)]);
        AndroidManagementEnrollment::findOrFail($device->id)->update(['state' => AndroidManagementEnrollment::STANDARD_MONITORING]);
        $this->publish($base, [self::CALCULATOR], [self::CALCULATOR], $target)->assertUnprocessable();
    }
}
