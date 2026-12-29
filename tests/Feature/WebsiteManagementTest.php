<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class WebsiteManagementTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = '/admin/website-management';
    private const SYNC = 'https://qa.example.test/api/v1/devices/website-policy/sync';

    private function tenant(): array
    {
        $user = User::factory()->create(['role' => 'super_admin']);
        $organization = (string) Str::uuid();
        DB::table('android_management_organizations')->insert(['id' => $organization, 'name' => $organization]);
        DB::table('android_management_memberships')->insert(['organization_id' => $organization, 'user_id' => $user->id]);

        return [$user, $organization];
    }

    private function publish(string $organization, array $overrides = [])
    {
        return $this->postJson(self::ADMIN.'/'.$organization.'/publish', $overrides + [
            'name' => 'QA Browse', 'mode' => 'allowlist', 'version' => 0,
            'rules' => "https://portal.example.test\nhttps://*.login.example.test:8443", 'enabled' => 1,
        ]);
    }

    public function test_scoped_policy_publish_sync_compliance_stale_edit_and_restore(): void
    {
        [$admin, $organization] = $this->tenant();
        $token = Str::random(48);
        $device = Device::factory()->create(['status' => 'enrolled', 'platform' => 'windows', 'api_token_hash' => hash('sha256', $token)]);
        $this->postJson(self::SYNC)->assertUnauthorized();
        $this->withToken($token)->postJson(self::SYNC)->assertOk()->assertJsonPath('website_policy', null);

        $this->actingAs($admin)->get(self::ADMIN)->assertOk()->assertSee('Website Management');
        $this->publish($organization)->assertRedirect();
        $id = DB::table('website_policies')->value('id');
        $this->postJson(self::ADMIN.'/'.$organization.'/devices', ['device_id' => $device->id])->assertRedirect();
        $this->postJson(self::ADMIN.'/'.$organization.'/assignments', [
            'kind' => 'platform', 'target' => 'windows', 'policy_id' => $id,
        ])->assertRedirect();
        $response = $this->withToken($token)->postJson(self::SYNC)->assertOk()
            ->assertJsonPath('website_policy.mode', 'allowlist')
            ->assertJsonPath('website_policy.rules.0.host', 'portal.example.test')
            ->assertJsonPath('website_policy.rules.1.subdomains', true)
            ->assertJsonPath('website_policy.rules.1.port', 8443);
        $revision = $response->json('website_policy.revision');
        $this->postJson(self::SYNC, ['revision' => $revision, 'status' => 'applied', 'scope' => 'windows_browser_registry'])->assertOk();
        $this->assertDatabaseHas('website_managed_devices', ['device_id' => $device->id, 'status' => 'applied', 'reported_revision' => $revision]);
        $this->get(self::ADMIN.'?organization='.$organization)->assertOk()->assertSee('windows_browser_registry');
        $export = $this->get(self::ADMIN.'/'.$organization.'/compliance.csv')->assertOk();
        $this->assertStringContainsString($device->device_uid.',windows,applied,windows_browser_registry', $export->streamedContent());

        $this->publish($organization, ['policy_id' => $id, 'version' => 1, 'mode' => 'blocklist'])->assertRedirect();
        $this->publish($organization, ['policy_id' => $id, 'version' => 1])->assertConflict();
        $this->publish($organization, ['policy_id' => $id, 'version' => 2, 'restore' => 1])->assertRedirect();
        $this->postJson(self::SYNC)->assertOk()->assertJsonPath('website_policy.version', 3)->assertJsonPath('website_policy.mode', 'allowlist');
        $this->assertDatabaseCount('website_policy_versions', 3);
        $this->assertDatabaseHas('audit_logs', ['action' => 'website_policy.published', 'user_id' => $admin->id]);
    }

    public function test_access_observations_require_android_reporting_authorization_and_are_deduplicated(): void
    {
        [$admin, $organization] = $this->tenant();
        $employee = \App\Models\Employee::factory()->create();
        $token = Str::random(48);
        $reportingKey = 'browser_'.Str::random(48);
        $device = Device::factory()->create(['status' => 'enrolled', 'platform' => 'android',
            'employee_id' => $employee->id, 'api_token_hash' => hash('sha256', $token)]);
        $device->update(['browser_token_hash' => $device->hashBrowserToken($reportingKey)]);
        $this->actingAs($admin);
        $this->postJson(self::ADMIN.'/'.$organization.'/devices', ['device_id' => $device->id])->assertRedirect();
        $revision = $this->withToken($token)->postJson(self::SYNC)->json('website_policy.revision');
        $event = ['id' => (string) Str::uuid(), 'revision' => $revision, 'decision' => 'blocked',
            'host' => 'portal.example.test', 'time' => now()->timestamp];
        $this->postJson(self::SYNC, ['events' => [$event]])->assertOk()->assertJsonCount(0, 'accepted_events');
        $this->withHeader('X-Website-Reporting-Key', $reportingKey);
        $this->postJson(self::SYNC, ['events' => [$event]])->assertOk()->assertJsonPath('accepted_events.0', $event['id']);
        $this->postJson(self::SYNC, ['events' => [$event]])->assertOk();
        $this->assertDatabaseCount('website_access_events', 1);
        $export = $this->get(self::ADMIN.'/'.$organization.'/access.csv?decision=blocked')->assertOk();
        $this->assertStringContainsString('portal.example.test,blocked', $export->streamedContent());
    }

    public function test_rejects_cross_tenant_bindings_and_unsafe_rules(): void
    {
        [$admin, $organization] = $this->tenant();
        [$other, $otherOrganization] = $this->tenant();
        $device = Device::factory()->create(['platform' => 'android']);
        $this->actingAs($admin);
        foreach (['https://site.example@evil.test', 'https://site.example/a/%2e%2e', 'http://site.example', 'https://site.example:65536', 'https://site.example/a/../b'] as $rule) {
            $this->publish($organization, ['rules' => $rule])->assertUnprocessable()->assertJsonValidationErrors('rules');
        }
        $this->postJson(self::ADMIN.'/'.$organization.'/devices', ['device_id' => $device->id])->assertRedirect();
        $this->actingAs($other)->get(self::ADMIN.'?organization='.$organization)->assertNotFound();
        $this->publish($organization)->assertNotFound();
        $this->postJson(self::ADMIN.'/'.$otherOrganization.'/devices', ['device_id' => $device->id])->assertNotFound();
        $this->get('/admin/devices/'.$device->id)->assertNotFound();
        $this->get(self::ADMIN.'/'.$organization.'/compliance.csv')->assertNotFound();
    }
}
