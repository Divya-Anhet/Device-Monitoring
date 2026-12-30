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
            protected function validateArchive(string $path): void {}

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
        $bytes = $this->archive(['AndroidManifest.xml' => 'manifest placeholder']);
        $url = 'https://example.test/admin/android-apps/'.$organization;
        $data = [
            'name' => 'Pilot', 'package_id' => 'org.example.pilot', 'version_code' => 1,
            'sha256' => hash('sha256', $bytes),
        ];

        $this->actingAs($admin)->postJson($url, ['apk' => UploadedFile::fake()->createWithContent('pilot.apk', $bytes)] + $data)
            ->assertServiceUnavailable()->assertJsonPath('message', 'Android SDK inspection is unavailable. Ask the server administrator to check ANDROID_AAPT.');
        $this->from($url)->post($url, ['apk' => UploadedFile::fake()->createWithContent('pilot.apk', $bytes)] + $data)
            ->assertRedirect($url)->assertSessionHasErrors('apk');

        $this->assertDatabaseCount('managed_apps', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    private function archive(array $entries): string
    {
        $path = tempnam(sys_get_temp_dir(), 'dm-apk-fixture-');
        try {
            $zip = new \ZipArchive;
            $this->assertTrue($zip->open($path, \ZipArchive::OVERWRITE));
            foreach ($entries as $name => $contents) {
                $zip->addFromString($name, $contents);
            }
            $this->assertTrue($zip->close());

            return file_get_contents($path);
        } finally {
            unlink($path);
        }
    }

    public function test_preview_rejects_corrupt_and_unsafe_archives_without_storing_temporary_files(): void
    {
        Storage::fake('local');
        [$organization, $admin] = $this->organization();
        $url = 'https://example.test/admin/android-apps/'.$organization.'/analyze';
        $this->actingAs($admin);
        foreach (['not a zip', $this->archive(['AndroidManifest.xml' => 'manifest', '../outside' => 'bad path'])] as $bytes) {
            $this->postJson($url, ['apk' => UploadedFile::fake()->createWithContent('bad.apk', $bytes)])
                ->assertUnprocessable()->assertJsonValidationErrors('apk');
        }
        $this->assertDatabaseCount('managed_apps', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_review_binds_file_and_actor_and_finalization_checks_current_signer_decision(): void
    {
        Storage::fake('local');
        [$organization, $admin] = $this->organization();
        [$foreignOrganization, $foreignAdmin] = $this->organization();
        $url = 'https://example.test/admin/android-apps/'.$organization;
        $bytes = $this->archive(['AndroidManifest.xml' => 'fixture']);
        $fingerprint = str_repeat('a', 64);
        $this->app->instance(ApprovedAndroidApk::class, new class extends ApprovedAndroidApk
        {
            protected function inspect(array $command): string
            {
                return in_array('badging', $command, true)
                    ? "package: name='org.example.pilot' versionCode='42' versionName='2.1'\nsdkVersion:'31'\ntargetSdkVersion:'34'\napplication-label:'Owner's Calendar'\n"
                    : 'Signer #1 certificate SHA-256 digest: '.str_repeat('a', 64);
            }
        });
        $file = fn (?string $contents = null) => UploadedFile::fake()->createWithContent('pilot.apk', $contents ?? $bytes);
        $review = $this->actingAs($admin)->postJson($url.'/analyze', ['apk' => $file()])->assertOk()
            ->assertJsonPath('metadata.name', "Owner's Calendar")->assertJsonPath('metadata.package_id', 'org.example.pilot')
            ->assertJsonPath('metadata.version_code', 42)->assertJsonPath('metadata.version_name', '2.1')
            ->assertJsonPath('metadata.min_sdk', 31)->assertJsonPath('metadata.target_sdk', 34)
            ->assertJsonPath('metadata.size_bytes', strlen($bytes))->assertJsonPath('metadata.sha256', hash('sha256', $bytes))
            ->assertJsonPath('metadata.signers.0', $fingerprint)->assertJsonPath('metadata.signer_status', 'not_approved')
            ->json('review');
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->postJson($url, ['apk' => $file(), 'review' => $review])->assertUnprocessable();
        $this->actingAs($foreignAdmin)->postJson($url.'/analyze', ['apk' => $file()])->assertNotFound();
        $this->postJson('https://example.test/admin/android-apps/'.$foreignOrganization, ['apk' => $file(), 'review' => $review])
            ->assertNotFound();
        $decision = ['fingerprint' => $fingerprint, 'approved' => true, 'reason' => 'Verified with QA owner', 'confirm' => true];
        $this->actingAs($admin)->postJson($url.'/signers', $decision)->assertUnprocessable()->assertJsonValidationErrors('identity_verified');
        $this->postJson($url.'/signers', $decision + ['identity_verified' => true])->assertOk();
        $this->postJson($url, ['apk' => $file('different bytes'), 'review' => $review])->assertUnprocessable()->assertJsonValidationErrors('apk');

        config(['android_management.trusted_signers.'.$organization => [$fingerprint]]);
        $this->postJson($url.'/signers', array_replace($decision, ['approved' => false]))->assertOk();
        $this->postJson($url.'/analyze', ['apk' => $file()])->assertOk()->assertJsonPath('metadata.signer_status', 'revoked');
        $this->postJson($url, ['apk' => $file(), 'review' => $review])->assertUnprocessable();
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->postJson($url.'/signers', $decision + ['identity_verified' => true])->assertOk();
        $this->postJson($url, ['apk' => $file(), 'review' => $review, 'package_id' => 'ignored.by.server', 'version_code' => 99])
            ->assertCreated()->assertJsonPath('package_id', 'org.example.pilot')->assertJsonPath('version_code', 42)
            ->assertJsonPath('sha256', hash('sha256', $bytes))->assertJsonMissingPath('apk_path');
        $this->travel(21)->minutes();
        $this->postJson($url, ['apk' => $file(), 'review' => $review])->assertUnprocessable()->assertJsonValidationErrors('apk');
        $this->assertDatabaseCount('managed_apps', 1);
    }

    public function test_real_sdk_extracts_signed_fixture_and_rejects_signature_tampering(): void
    {
        $fixture = getenv('DM_TEST_APK_FIXTURE');
        $aapt = getenv('DM_TEST_AAPT');
        $apksigner = getenv('DM_TEST_APKSIGNER');
        if (! $fixture || ! $aapt || ! $apksigner) {
            $this->markTestSkipped('Set DM_TEST_APK_FIXTURE, DM_TEST_AAPT and DM_TEST_APKSIGNER for the local signed Kiosk Lab 1 integration test.');
        }

        Storage::fake('local');
        [$organization, $admin] = $this->organization();
        config(['android_management.aapt' => $aapt, 'android_management.apksigner' => $apksigner]);
        $url = 'https://example.test/admin/android-apps/'.$organization;
        $bytes = file_get_contents($fixture);
        $this->actingAs($admin)->postJson($url.'/analyze', ['apk' => UploadedFile::fake()->createWithContent('lab.apk', $bytes)])
            ->assertOk()->assertJsonPath('metadata.package_id', 'org.example.kiosklab1')->assertJsonPath('metadata.version_code', 1)
            ->assertJsonPath('metadata.name_is_fallback', true)
            ->assertJsonPath('metadata.sha256', hash_file('sha256', $fixture))
            ->assertJsonPath('metadata.signers.0', '774640ae5255c6c0c75f91278539a21ae0a174f3c5064c05f41e2e7084a68cd1');

        // Modify signed dex data, leaving the manifest and ZIP directory readable.
        $name = strpos($bytes, 'classes.dex');
        $this->assertNotFalse($name);
        $this->assertSame("PK\x03\x04", substr($bytes, $name - 30, 4));
        $extraLength = unpack('v', substr($bytes, $name - 2, 2))[1];
        $data = $name + strlen('classes.dex') + $extraLength + 5;
        $bytes[$data] = chr(ord($bytes[$data]) ^ 1);
        $this->postJson($url.'/analyze', ['apk' => UploadedFile::fake()->createWithContent('lab.apk', $bytes)])
            ->assertUnprocessable()->assertJsonPath('signer_status', 'invalid_signature');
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

