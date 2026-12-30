<?php

namespace Tests\Feature;

use App\Models\AndroidManagementEnrollment;
use App\Models\Device;
use App\Models\Employee;
use App\Models\ManagedApp;
use App\Models\User;
use App\Services\AndroidApkUploadLimits;
use App\Services\AndroidAppJobs;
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

    public function test_analysis_and_final_upload_share_the_effective_byte_limit(): void
    {
        Storage::fake('local');
        [$organization, $admin] = $this->organization();
        $url = 'https://example.test/admin/android-apps/'.$organization;
        config(['android_management.apk_max_upload_mib' => 1, 'android_management.apk_proxy_body_max_mib' => 0,
            'android_management.trusted_signers.'.$organization => [str_repeat('a', 64)]]);
        $maximum = AndroidApkUploadLimits::maxFileBytes();
        $this->assertSame(1048576, $maximum);
        $this->app->instance(ApprovedAndroidApk::class, new class extends ApprovedAndroidApk
        {
            protected function inspect(array $command): string
            {
                return in_array('badging', $command, true)
                    ? "package: name='org.example.limit' versionCode='1' versionName='1.0'\n"
                    : 'Signer #1 certificate SHA-256 digest: '.str_repeat('a', 64);
            }
        });
        $bytes = $this->archive(['AndroidManifest.xml' => 'fixture']);
        $file = function (int $size) use ($bytes): UploadedFile {
            $apk = UploadedFile::fake()->createWithContent('limit.apk', $bytes);
            $apk->sizeToReport = $size;

            return $apk;
        };
        $this->actingAs($admin)->get($url)->assertOk()->assertSee('data-apk-max-bytes="1048576"', false)
            ->assertSee('Maximum APK size is 1.00 MiB (1,048,576 bytes).');
        $this->postJson($url.'/analyze', ['apk' => $file($maximum - 1)])->assertOk();
        $review = $this->postJson($url.'/analyze', ['apk' => $file($maximum)])
            ->assertOk()->assertJsonPath('metadata.size_bytes', $maximum)->json('review');

        foreach ([$url.'/analyze', $url] as $endpoint) {
            $this->postJson($endpoint, ['apk' => $file($maximum + 1), 'review' => $review])
                ->assertStatus(413)->assertJsonPath('limit_stage', 'application_file_limit')
                ->assertJsonPath('selected_bytes', $maximum + 1)->assertJsonPath('max_bytes', $maximum)
                ->assertSee('1,048,577 bytes')->assertSee('1,048,576 bytes');
        }
        $this->assertDatabaseCount('managed_apps', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());

        $this->postJson($url, ['apk' => $file($maximum), 'review' => $review])
            ->assertCreated()->assertJsonPath('sha256', hash('sha256', $bytes))->assertJsonMissingPath('apk_path');
    }

    public function test_upload_reports_php_file_and_request_body_limits_separately(): void
    {
        [$organization, $admin] = $this->organization();
        $url = 'https://example.test/admin/android-apps/'.$organization;
        $this->actingAs($admin);
        $postLimit = ini_parse_quantity(ini_get('post_max_size') ?: '0');
        $this->assertGreaterThan(0, $postLimit, 'Run upload tests with a finite PHP post_max_size.');
        foreach ([$url, $url.'/analyze'] as $endpoint) {
            $file = new UploadedFile(__FILE__, 'over-limit.apk', null, UPLOAD_ERR_INI_SIZE, true);
            $this->postJson($endpoint, ['apk' => $file])->assertStatus(413)
                ->assertJsonPath('limit_stage', 'php_upload_max_filesize')
                ->assertJsonPath('selected_bytes', null)->assertJsonPath('max_bytes', AndroidApkUploadLimits::maxFileBytes());

            $this->call('POST', $endpoint, [], [], [], [
                'HTTP_ACCEPT' => 'application/json',
                'CONTENT_LENGTH' => (string) ($postLimit + 1),
            ])->assertStatus(413)->assertJsonPath('limit_stage', 'php_post_max_size');
        }
        $this->call('POST', 'https://example.test/admin/apps', [], [], [], [
            'HTTP_ACCEPT' => 'application/json',
            'CONTENT_LENGTH' => (string) ($postLimit + 1),
        ])->assertStatus(413)->assertJsonMissingPath('limit_stage');
        $this->assertDatabaseCount('managed_apps', 0);
    }

    public function test_declared_proxy_limit_accounts_for_multipart_headroom(): void
    {
        config(['android_management.apk_max_upload_mib' => 200, 'android_management.apk_proxy_body_max_mib' => 1]);
        $this->assertSame(1048576 - 65536, AndroidApkUploadLimits::maxFileBytes());
    }

    public function test_final_upload_preserves_storage_reserve_and_keeps_protected_package_rule(): void
    {
        Storage::fake('local');
        [$organization, $admin] = $this->organization();
        $url = 'https://example.test/admin/android-apps/'.$organization;
        config(['android_management.apk_storage_reserve_mib' => 2147483647,
            'android_management.trusted_signers.'.$organization => [str_repeat('a', 64)]]);
        $this->app->instance(ApprovedAndroidApk::class, new class extends ApprovedAndroidApk
        {
            protected function inspect(array $command): string
            {
                if (in_array('badging', $command, true)) {
                    $archive = new \ZipArchive;
                    $archive->open(end($command), \ZipArchive::RDONLY);
                    $name = $archive->getFromName('AndroidManifest.xml') === 'agent' ? 'com.company.deviceagent' : 'org.example.reserve';
                    $archive->close();

                    return "package: name='$name' versionCode='1' versionName='1.0'\n";
                }

                return 'Signer #1 certificate SHA-256 digest: '.str_repeat('a', 64);
            }
        });
        $fixture = fn (string $label) => UploadedFile::fake()->createWithContent('app.apk', $this->archive(['AndroidManifest.xml' => $label]));
        $this->actingAs($admin)->postJson($url.'/analyze', ['apk' => $fixture('agent')])
            ->assertUnprocessable()->assertSee('This package is protected');

        $bytes = $this->archive(['AndroidManifest.xml' => 'private fixture']);
        $file = fn () => UploadedFile::fake()->createWithContent('private.apk', $bytes);
        $review = $this->postJson($url.'/analyze', ['apk' => $file()])->assertOk()->json('review');
        $this->postJson($url, ['apk' => $file(), 'review' => $review])
            ->assertStatus(507)->assertSee('insufficient confirmed free space');
        $this->assertDatabaseCount('managed_apps', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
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

    public function test_catalog_apk_larger_than_the_agent_download_cap_cannot_queue_install(): void
    {
        $disk = Storage::fake('local');
        [$organization, $admin, $device] = $this->organization();
        $signer = str_repeat('a', 64);
        config(['android_management.trusted_signers.'.$organization => [$signer]]);
        $app = ManagedApp::create([
            'organization_id' => $organization, 'platform' => 'android', 'name' => 'Large fixture',
            'package_id' => 'org.example.large', 'version' => '1.0', 'version_code' => 1, 'download_url' => '/private',
            'sha256' => str_repeat('b', 64), 'signer_sha256' => $signer, 'apk_path' => 'large.apk',
        ]);
        $path = $disk->path($app->apk_path);
        $file = fopen($path, 'w+b');
        try {
            $maximum = AndroidAppJobs::MAX_INSTALL_APK_BYTES;
            $this->assertTrue(ftruncate($file, $maximum + 1));
            clearstatcache(true, $path);
            $url = "https://example.test/admin/android-apps/$organization/$app->id/commands";
            $install = ['target_type' => 'device', 'target_id' => $device->id, 'action' => 'install'];
            $this->actingAs($admin)->postJson($url, $install)->assertUnprocessable()
                ->assertJsonValidationErrors('action')->assertSee('104,857,601 bytes')->assertSee('104,857,600 bytes');
            $this->assertDatabaseCount('device_commands', 0);

            $this->assertTrue(ftruncate($file, $maximum));
            clearstatcache(true, $path);
            $this->postJson($url, $install)->assertAccepted();
        } finally {
            fclose($file);
        }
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

