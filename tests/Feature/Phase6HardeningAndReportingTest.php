<?php

namespace Tests\Feature;

use App\Models\AndroidManagementEnrollment;
use App\Models\Device;
use App\Models\Location;
use App\Models\SecurityAlert;
use App\Models\User;
use App\Models\Zone;
use App\Services\AndroidKioskRecovery;
use App\Services\AndroidPolicySync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class Phase6HardeningAndReportingTest extends TestCase
{
    use RefreshDatabase;

    private function setupAndroidOrg(): array
    {
        config([
            'android_management.enabled' => true,
            'android_management.policies_enabled' => true,
            'android_management.enterprise_apps_enabled' => true,
            'android_management.experience_enabled' => true,
        ]);

        $org = (string) Str::uuid();
        $admin = User::factory()->create(['role' => 'super_admin']);
        DB::table('android_management_organizations')->insert(['id' => $org, 'name' => 'Org ' . substr($org, 0, 8)]);
        DB::table('android_management_memberships')->insert(['organization_id' => $org, 'user_id' => $admin->id]);

        $device = Device::factory()->create([
            'platform' => 'android',
            'status' => 'enrolled',
            'api_token_hash' => hash('sha256', 'tok-' . $org),
        ]);

        $enrollment = AndroidManagementEnrollment::create([
            'device_id' => $device->id,
            'organization_id' => $org,
            'state' => 'enrolled',
            'reported_at' => now(),
            'capabilities' => ['sdk_int' => 34, 'device_owner' => true, 'device_admin_active' => true],
        ]);

        return [$org, $admin, $device, $enrollment];
    }

    public function test_agent_uninstall_and_prolonged_offline_raise_security_alerts(): void
    {
        $token = Str::random(40);
        $device = Device::factory()->create([
            'platform' => 'windows',
            'status' => 'enrolled',
            'api_token_hash' => hash('sha256', $token),
            'last_seen_at' => now(),
        ]);

        $this->withToken($token)
            ->postJson('/api/v1/devices/uninstall')
            ->assertOk();

        $this->assertDatabaseHas('security_alerts', [
            'device_id' => $device->id,
            'alert_type' => 'agent_uninstalled',
            'severity' => 'high',
        ]);

        $staleDevice = Device::factory()->create([
            'platform' => 'windows',
            'status' => 'enrolled',
            'last_seen_at' => now()->subHours(26),
        ]);

        $this->artisan('monitoring:detect-offline-devices')->assertExitCode(0);
        $this->artisan('monitoring:detect-offline-devices')->assertExitCode(0);

        $this->assertSame(1, SecurityAlert::where('device_id', $staleDevice->id)->where('alert_type', 'prolonged_offline')->count());
    }

    public function test_android_compliance_and_kiosk_audit_reports_enforce_org_isolation_and_export_csv(): void
    {
        [$org1, $admin1, $device1] = $this->setupAndroidOrg();
        [$org2] = $this->setupAndroidOrg();

        $otherAdmin = User::factory()->create(['role' => 'super_admin']);

        $this->actingAs($admin1)
            ->get(route('admin.reports.android-compliance'))
            ->assertOk()
            ->assertSee($device1->device_uid);

        $this->actingAs($admin1)
            ->get(route('admin.reports.android-compliance', ['organization_id' => $org2]))
            ->assertNotFound();

        $csv = $this->actingAs($admin1)
            ->get(route('admin.reports.android-compliance', ['export' => 'csv']));
        $csv->assertOk();
        $this->assertStringContainsString('text/csv', (string) $csv->headers->get('content-type'));
        $this->assertStringContainsString($device1->device_uid, $csv->streamedContent());

        $this->actingAs($otherAdmin)
            ->get(route('admin.reports.android-compliance'))
            ->assertOk()
            ->assertDontSee($device1->device_uid);

        $this->actingAs($admin1)
            ->get(route('admin.reports.android-kiosk-audit', ['export' => 'csv']))
            ->assertOk();
    }

    public function test_kiosk_lease_timestamps_are_persisted_and_exposed_in_compliance(): void
    {
        [$org, $admin, $device, $enrollment] = $this->setupAndroidOrg();

        config(['android_management.trusted_signers.'.$org => [str_repeat('a', 64)]]);
        \App\Models\ManagedApp::create([
            'organization_id' => $org, 'platform' => 'android', 'name' => 'Kiosk QA',
            'package_id' => 'org.example.kiosk', 'version' => '1', 'version_code' => 1,
            'download_url' => '/private', 'signer_sha256' => str_repeat('a', 64), 'sha256' => str_repeat('b', 64),
        ]);
        $policyId = DB::table('android_policies')->insertGetId([
            'organization_id' => $org,
            'name' => 'Kiosk Lease Test',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $versionId = DB::table('android_policy_versions')->insertGetId([
            'policy_id' => $policyId,
            'version' => 1,
            'settings' => json_encode([
                'disable_camera' => false,
                'block_unknown_sources' => false,
                'kiosk' => ['mode' => 'single', 'packages' => ['org.example.kiosk'], 'features' => []],
            ]),
            'created_at' => now(),
            'created_by' => $admin->id,
        ]);
        DB::table('android_policy_devices')->insert([
            'device_id' => $device->id,
            'policy_id' => $policyId,
        ]);

        $recovery = app(AndroidKioskRecovery::class);
        $recovery->issue($enrollment);
        $auth = $recovery->authorization($enrollment);

        $this->assertNotNull($auth);
        $this->assertSame($versionId, $auth['version_id']);

        $row = DB::table('android_kiosk_recoveries')->where('device_id', $device->id)->first();
        $this->assertNotNull($row->lease_issued_at);
        $this->assertNotNull($row->lease_expires_at);

        $compliance = app(AndroidPolicySync::class)->complianceFor($enrollment->fresh('device'));
        $this->assertSame('issued', $compliance['kiosk_lease']['status']);
        $this->assertSame('awaiting_confirmation', $compliance['kiosk_enforcement']['status']);
        $this->assertNull($compliance['kiosk_enforcement']['mode']);
        $this->assertTrue($compliance['kiosk_lease']['recovery_issued']);

        $sync = app(AndroidPolicySync::class);
        $version = $sync->version($enrollment);
        $settings = AndroidPolicySync::DEFAULTS + ['kiosk' => ['mode' => 'single']];
        $first = $sync->queue($enrollment, $version, $admin->id, $settings);
        $first->update(['status' => 'sent', 'sent_at' => now()]);
        $sync->report($device, $first->id, AndroidPolicySync::DEFAULTS + ['kiosk_mode' => 'off'], true);
        $this->assertSame('failed', $sync->complianceFor($enrollment->fresh('device'))['kiosk_enforcement']['status']);

        $second = $sync->queue($enrollment, $version, $admin->id, $settings);
        $second->update(['status' => 'sent', 'sent_at' => now()]);
        $sync->report($device, $second->id, AndroidPolicySync::DEFAULTS + ['kiosk_mode' => 'single'], false);
        $this->assertSame('confirmed', $sync->complianceFor($enrollment->fresh('device'))['kiosk_enforcement']['status']);

        DB::table('android_kiosk_recoveries')->where('device_id', $device->id)->update(['lease_expires_at' => now()->subSecond()]);
        $expired = $sync->complianceFor($enrollment->fresh('device'));
        $this->assertSame('expired', $expired['kiosk_lease']['status']);
        $this->assertNull($expired['kiosk_enforcement']['mode']);

        $this->assertNotNull($recovery->authorization($enrollment));
        $this->assertSame('issued', $sync->complianceFor($enrollment->fresh('device'))['kiosk_lease']['status']);
        $enrollment->update(['reported_at' => now()->subMinutes(6)]);
        $this->assertSame('unknown_or_stale', $sync->complianceFor($enrollment->fresh('device'))['kiosk_enforcement']['status']);
        $enrollment->update(['reported_at' => now()]);
        $recovery->recordExit($enrollment, $versionId, 'remote_administrator');
        $this->assertSame('deactivation_pending', $sync->complianceFor($enrollment->fresh('device'))['kiosk_enforcement']['status']);
        $recovery->recordExit($enrollment, $versionId, 'administrator');
        $this->assertSame('exited', $sync->complianceFor($enrollment->fresh('device'))['kiosk_enforcement']['status']);
        $this->assertNull($recovery->authorization($enrollment));
    }

    public function test_compliance_csv_handles_multiple_chunks_formulas_filters_and_empty_exports(): void
    {
        [$org, $admin, $device] = $this->setupAndroidOrg();
        $device->update(['name' => '=DO_NOT_EVALUATE']);
        for ($i = 0; $i < 420; $i++) {
            $extra = Device::factory()->create(['platform' => 'android', 'status' => 'enrolled']);
            AndroidManagementEnrollment::create(['device_id' => $extra->id, 'organization_id' => $org, 'state' => 'enrolled']);
        }
        [$foreignOrg, , $foreignDevice] = $this->setupAndroidOrg();
        $foreignDevice->update(['name' => 'Foreign export marker']);

        $url = route('admin.reports.android-compliance');
        DB::enableQueryLog();
        try {
            $csv = $this->actingAs($admin)->get($url.'?export=csv&status=unassigned')->assertOk()->streamedContent();
            $this->assertLessThan(100, count(DB::getQueryLog()), 'The export should query each chunk in batches.');
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $lines = preg_split('/\\R/', trim($csv));
        $this->assertCount(422, $lines);
        $this->assertStringContainsString("'=DO_NOT_EVALUATE", $csv);
        $this->assertStringNotContainsString('Foreign export marker', $csv);
        $empty = $this->get($url.'?export=csv&status=noncompliant')->assertOk()->streamedContent();
        $this->assertCount(1, preg_split('/\\R/', trim($empty)));
        $this->get($url.'?export=csv&organization_id='.$foreignOrg)->assertNotFound();
    }

    public function test_acknowledged_offline_alert_stays_open_until_the_device_recovers(): void
    {
        $token = Str::random(40);
        $device = Device::factory()->create([
            'platform' => 'windows', 'status' => 'enrolled',
            'api_token_hash' => hash('sha256', $token), 'last_seen_at' => now()->subHours(30),
        ]);
        $this->artisan('monitoring:detect-offline-devices')->assertExitCode(0);
        $active = SecurityAlert::where('device_id', $device->id)->where('alert_type', 'prolonged_offline')->firstOrFail();
        $active->update(['acknowledged_at' => now()]);
        $this->artisan('monitoring:detect-offline-devices')->assertExitCode(0);
        $this->assertSame(1, SecurityAlert::where('device_id', $device->id)->where('alert_type', 'prolonged_offline')->count());

        $this->withToken($token)->postJson('/api/v1/devices/heartbeat')->assertOk();
        $this->assertNotNull($active->fresh()->resolved_at);
        $device->fresh()->update(['last_seen_at' => now()->subHours(30)]);
        $this->artisan('monitoring:detect-offline-devices')->assertExitCode(0);
        $this->assertSame(2, SecurityAlert::where('device_id', $device->id)->where('alert_type', 'prolonged_offline')->count());
        $this->assertDatabaseMissing('security_alerts', ['device_id' => $device->id, 'alert_type' => 'agent_uninstalled']);
    }

    public function test_dynamic_zones_and_locations_block_deletion_when_referenced(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $zone = Zone::create(['name' => 'South Zone']);
        $location = Location::create(['zone_id' => $zone->id, 'name' => 'Chennai HQ']);
        Device::factory()->create(['zone_id' => $zone->id, 'location_id' => $location->id]);

        $this->actingAs($admin)
            ->delete(route('admin.masters.zones.destroy', $zone))
            ->assertSessionHasErrors('zone');
        $this->assertDatabaseHas('zones', ['id' => $zone->id]);

        $this->actingAs($admin)
            ->delete(route('admin.masters.locations.destroy', $location))
            ->assertSessionHasErrors('location');
        $this->assertDatabaseHas('locations', ['id' => $location->id]);

        $unusedZone = Zone::create(['name' => 'Unused Zone']);
        $unusedLoc = Location::create(['zone_id' => $unusedZone->id, 'name' => 'Temp Site']);

        $this->actingAs($admin)
            ->delete(route('admin.masters.locations.destroy', $unusedLoc))
            ->assertRedirect(route('admin.masters.locations'));
        $this->assertDatabaseMissing('locations', ['id' => $unusedLoc->id]);

        $this->actingAs($admin)
            ->delete(route('admin.masters.zones.destroy', $unusedZone))
            ->assertRedirect(route('admin.masters.zones'));
        $this->assertDatabaseMissing('zones', ['id' => $unusedZone->id]);
    }

    public function test_rbac_expired_leases_empty_and_large_csv_exports_and_asset_code_uniqueness(): void
    {
        $nonAdmin = User::factory()->create(['role' => 'user']);
        $this->actingAs($nonAdmin)->get(route('admin.reports.android-compliance'))->assertForbidden();
        $this->actingAs($nonAdmin)->get(route('admin.reports.android-kiosk-audit'))->assertForbidden();
        $this->actingAs($nonAdmin)->get(route('admin.masters.zones'))->assertForbidden();

        [$org, $admin, $device, $enrollment] = $this->setupAndroidOrg();
        $compliance = app(AndroidPolicySync::class)->complianceFor($enrollment);
        $this->assertSame('not_issued', $compliance['kiosk_lease']['status']);
        $this->assertFalse($compliance['kiosk_lease']['recovery_issued']);

        // Expired lease state
        DB::table('android_kiosk_recoveries')->insert([
            'device_id' => $device->id,
            'recovery_hash' => hash('sha256', str_repeat('a', 32)),
            'lease_issued_at' => now()->subMinutes(10),
            'lease_expires_at' => now()->subMinutes(5),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $expired = app(AndroidPolicySync::class)->complianceFor($enrollment->fresh('device'));
        // The historical timestamp has no associated policy version and is ignored.
        $this->assertSame('not_issued', $expired['kiosk_lease']['status']);

        // Large dataset (>500 rows) chunked CSV export
        $rows = [];
        for ($i = 0; $i < 550; $i++) {
            $rows[] = [
                'user_id' => $admin->id,
                'action' => 'android_policy.published',
                'target_type' => 'Device',
                'target_id' => $device->id,
                'meta' => json_encode(['organization_id' => $org, 'seq' => $i]),
                'created_at' => now(),
            ];
        }
        DB::table('audit_logs')->insert($rows);

        $csv = $this->actingAs($admin)->get(route('admin.reports.android-kiosk-audit', ['export' => 'csv']));
        $csv->assertOk();
        $lines = array_filter(explode("\n", trim($csv->streamedContent())));
        $this->assertCount(551, $lines);

        // Asset code uniqueness enforcement on update
        $zone = Zone::create(['name' => 'Audit Zone']);
        $loc = Location::create(['zone_id' => $zone->id, 'name' => 'Audit Loc']);
        $d1 = Device::factory()->create(['asset_code' => 'AST-UNIQ-1', 'zone_id' => $zone->id, 'location_id' => $loc->id]);
        $d2 = Device::factory()->create(['asset_code' => 'AST-UNIQ-2', 'zone_id' => $zone->id, 'location_id' => $loc->id]);

        $this->actingAs($admin)
            ->patch(route('admin.devices.asset-code.update', $d2), ['asset_code' => 'AST-UNIQ-1'])
            ->assertSessionHasErrorsIn('assetCode', ['asset_code']);
        $this->assertSame('AST-UNIQ-2', $d2->fresh()->asset_code);
    }
}
