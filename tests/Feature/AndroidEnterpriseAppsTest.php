<?php

namespace Tests\Feature;

use App\Models\AndroidManagementEnrollment;
use App\Models\Device;
use App\Models\Employee;
use App\Models\ManagedApp;
use App\Models\User;
use App\Services\ApprovedAndroidApk;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class AndroidEnterpriseAppsTest extends TestCase
{
    use RefreshDatabase;

    private const AGENT = 'https://example.test/api/v1/devices/android-apps';

    private function organization(): array
    {
        config(['android_management.enabled' => true, 'android_management.policies_enabled' => true, 'android_management.enterprise_apps_enabled' => true]);
        $organization = (string) Str::uuid();
        $admin = User::factory()->create(['role' => 'super_admin']);
        DB::table('android_management_organizations')->insert(['id' => $organization, 'name' => $organization]);
        DB::table('android_management_memberships')->insert(['organization_id' => $organization, 'user_id' => $admin->id]);
        $employee = Employee::create([
            'employee_id' => 'APP-'.Str::random(12), 'name' => 'Lab Employee', 'email' => Str::random(12).'@example.test',
            'department' => 'QA', 'designation' => 'Tester', 'joining_date' => '2026-01-01', 'status' => 'active',
        ]);
        $token = Str::random(40);
        $device = Device::factory()->create([
            'employee_id' => $employee->id, 'status' => 'enrolled', 'platform' => 'android', 'api_token_hash' => hash('sha256', $token),
        ]);
        AndroidManagementEnrollment::create([
            'device_id' => $device->id, 'organization_id' => $organization, 'state' => 'enrolled', 'reported_at' => now(),
            'capabilities' => ['device_owner' => true, 'device_admin_active' => true, 'sdk_int' => 34],
        ]);

        return [$organization, $admin, $device, $token];
    }

    public function test_upload_approves_hash_manifest_and_organization_signer_and_hides_private_asset(): void
    {
        Storage::fake('local');
        [$organization, $admin] = $this->organization();
        $url = 'https://example.test/admin/android-apps/'.$organization;
        $sha = hash('sha256', 'mock APK bytes');
        config(['android_management.trusted_signers.'.$organization => [str_repeat('a', 64)]]);
        $this->app->instance(ApprovedAndroidApk::class, new class extends ApprovedAndroidApk
        {
            protected function inspect(array $command): string
            {
                return in_array('badging', $command, true)
                    ? "SDK diagnostic preamble\npackage: name='org.example.pilot' versionCode='1' versionName='1.0'\n"
                    : 'Signer #1 certificate SHA-256 digest: '.str_repeat('a', 64);
            }
        });
        $data = ['name' => 'Pilot', 'package_id' => 'org.example.pilot', 'version_code' => 1, 'sha256' => $sha];
        $this->actingAs($admin)->postJson($url, ['apk' => UploadedFile::fake()->createWithContent('pilot.apk', 'wrong')] + $data)
            ->assertUnprocessable();
        $this->postJson($url, ['apk' => UploadedFile::fake()->createWithContent('pilot.apk', 'mock APK bytes')] + $data)
            ->assertCreated()->assertJsonMissingPath('apk_path');
        Storage::disk('local')->assertExists(ManagedApp::where('organization_id', $organization)->firstOrFail()->apk_path);
        $this->get($url)->assertOk()->assertSee('Pilot');
        $this->get('/admin/apps')->assertOk()->assertDontSee('org.example.pilot');
    }

    public function test_missing_manifest_tool_is_a_server_error_and_does_not_create_a_catalog_record(): void
    {
        Storage::fake('local');
        [$organization, $admin] = $this->organization();
        config(['android_management.aapt' => base_path('unavailable-sdk/aapt')]);
        $url = 'https://example.test/admin/android-apps/'.$organization;
        $data = [
            'name' => 'Pilot', 'package_id' => 'org.example.pilot', 'version_code' => 1,
            'sha256' => hash('sha256', 'mock APK bytes'),
        ];

        $this->actingAs($admin)->postJson($url, ['apk' => UploadedFile::fake()->createWithContent('pilot.apk', 'mock APK bytes')] + $data)
            ->assertServiceUnavailable()->assertJsonPath('message', 'Android SDK inspection is unavailable. Ask the server administrator to check ANDROID_AAPT.');
        $this->from($url)->post($url, ['apk' => UploadedFile::fake()->createWithContent('pilot.apk', 'mock APK bytes')] + $data)
            ->assertRedirect($url)->assertSessionHasErrors('apk');

        $this->assertDatabaseCount('managed_apps', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_command_is_tenant_owned_reports_readback_and_does_not_redeliver_an_uninstall(): void
    {
        Storage::fake('local');
        [$org, $admin, $device, $token] = $this->organization();
        [$otherOrg, $other, $otherDevice, $otherToken] = $this->organization();
        $fp = str_repeat('a', 64);
        config(['android_management.trusted_signers.'.$org => [$fp]]);
        Storage::disk('local')->put('pilot.apk', 'fixture');
        $app = ManagedApp::create([
            'organization_id' => $org, 'platform' => 'android', 'name' => 'Pilot', 'package_id' => 'org.example.pilot',
            'version' => '1.0', 'version_code' => 1, 'download_url' => '/private', 'sha256' => hash('sha256', 'fixture'),
            'signer_sha256' => $fp, 'apk_path' => 'pilot.apk',
        ]);
        $path = "/admin/android-apps/$org/{$app->id}/commands";
        $target = ['target_type' => 'device', 'target_id' => $device->id, 'action' => 'install'];
        $this->actingAs($other)->postJson('https://example.test'.$path, $target)->assertNotFound();
        $this->actingAs($admin)->postJson('https://example.test'.$path, array_replace($target, ['target_id' => $otherDevice->id]))->assertNotFound();
        $id = $this->postJson('https://example.test'.$path, $target)->assertAccepted()->json('commands.0');
        $this->postJson('https://example.test'.$path, $target)->assertJsonPath('commands.0', $id);
        $this->withToken($token)->postJson(self::AGENT.'/sync')->assertJsonPath('command.id', $id);
        $this->withToken($otherToken)->get(self::AGENT."/$id/download")->assertNotFound();
        $this->withToken($token)->get(self::AGENT."/$id/download")->assertDownload('approved.apk');
        $this->postJson(self::AGENT."/$id/result", [
            'reason' => 'verified', 'installed' => true, 'version_code' => 2, 'signer_matches' => true, 'suspended' => false,
        ])->assertNoContent();
        $this->assertDatabaseHas('device_commands', ['id' => $id, 'status' => 'failed']);
        $new = $this->postJson('https://example.test'.$path, array_replace($target, ['action' => 'uninstall']))
            ->assertAccepted()->json('commands.0');
        $this->postJson(self::AGENT.'/sync')->assertJsonPath('command.id', $new);
        $this->postJson(self::AGENT.'/sync')->assertJsonPath('command', null);
        $this->travel(6)->minutes();
        $this->postJson(self::AGENT.'/sync')->assertForbidden();
        AndroidManagementEnrollment::findOrFail($device->id)->update(['reported_at' => now()]);
        $this->postJson(self::AGENT.'/sync')->assertJsonPath('command', null);
        $this->assertDatabaseHas('device_commands', ['id' => $new, 'status' => 'failed']);
        $removed = ['reason' => 'verified', 'installed' => false, 'version_code' => null,
            'signer_matches' => false, 'suspended' => null];
        $this->postJson(self::AGENT."/$new/result", $removed)->assertNoContent();
        $this->postJson(self::AGENT."/$new/result", $removed)->assertNoContent();
        $this->assertDatabaseHas('device_commands', ['id' => $new, 'status' => 'success']);
    }
}

