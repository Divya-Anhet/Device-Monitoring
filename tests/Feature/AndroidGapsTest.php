<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\DeviceLocation;
use App\Models\PolicyAssignment;
use App\Models\PolicyProfile;
use App\Models\SecurityAlert;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AndroidGapsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Device $androidDevice;
    private string $plainToken;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['role' => 'super_admin']);
        $this->plainToken = 'dvt_android_gaps_token_123456';
        $this->androidDevice = Device::factory()->enrolled()->create([
            'platform' => 'android',
            'api_token_hash' => hash('sha256', $this->plainToken),
            'last_seen_at' => now(),
        ]);
    }

    public function test_battery_storage_ram_sync_and_missing_usage_access_raises_alert(): void
    {
        $res = $this->withToken($this->plainToken)
            ->postJson(route('api.v1.devices.heartbeat'), [
                'battery_level' => 84,
                'battery_status' => 'Discharging',
                'ram_total' => '8.0 GB',
                'ram_used' => '4.2 GB',
                'storage_total' => '128.0 GB',
                'storage_used' => '54.5 GB',
                'capabilities' => [
                    'device_owner' => true,
                    'usage_access_granted' => false,
                ],
            ]);

        $res->assertOk();

        $this->androidDevice->refresh();
        $this->assertSame(84, $this->androidDevice->battery_level);
        $this->assertSame('Discharging', $this->androidDevice->battery_status);
        $this->assertSame('8.0 GB', $this->androidDevice->ram_total);
        $this->assertSame('128.0 GB', $this->androidDevice->storage_total);

        $alert = SecurityAlert::where('device_id', $this->androidDevice->id)
            ->where('alert_type', 'usage_access_missing')
            ->first();
        $this->assertNotNull($alert);
    }

    public function test_location_requires_policy_opt_in_and_prunes_old_points(): void
    {
        // Blocked when not opted-in by policy
        $this->withToken($this->plainToken)
            ->postJson(route('api.v1.devices.location'), [
                'latitude' => 12.9716,
                'longitude' => 77.5946,
                'accuracy_meters' => 12.5,
            ])
            ->assertForbidden();

        // Opt in via policy profile
        $profile = PolicyProfile::create([
            'name' => 'Android Location Policy',
            'platform' => 'android',
            'settings' => [
                'location_tracking_enabled' => true,
                'location_interval_seconds' => 300,
            ],
            'version' => 1,
            'created_by' => $this->admin->id,
        ]);
        PolicyAssignment::create([
            'policy_profile_id' => $profile->id,
            'target_type' => 'device',
            'target_id' => $this->androidDevice->id,
            'assigned_by' => $this->admin->id,
        ]);

        // Now accepted
        $this->withToken($this->plainToken)
            ->postJson(route('api.v1.devices.location'), [
                'latitude' => 12.9716,
                'longitude' => 77.5946,
                'accuracy_meters' => 10.0,
            ])
            ->assertOk();

        // Old point beyond retention is pruned
        DeviceLocation::create([
            'device_id' => $this->androidDevice->id,
            'latitude' => 10.0,
            'longitude' => 70.0,
            'recorded_at' => now()->subDays(45),
        ]);

        $this->artisan('monitoring:prune-locations')->assertSuccessful();
        $this->assertEquals(1, DeviceLocation::where('device_id', $this->androidDevice->id)->count());

        // Device page shows screen-on time note and location
        $this->actingAs($this->admin)
            ->get(route('admin.devices.show', $this->androidDevice))
            ->assertOk()
            ->assertSee('Screen-on time')
            ->assertSee('(Android has no true idle time)')
            ->assertSee('12.97160, 77.59460');
    }
}
