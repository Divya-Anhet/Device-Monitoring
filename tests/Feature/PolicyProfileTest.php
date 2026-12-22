<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Device;
use App\Models\DevicePolicyStatus;
use App\Models\Employee;
use App\Models\Location;
use App\Models\PolicyProfile;
use App\Models\User;
use App\Models\Zone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PolicyProfileTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $employeeUser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['role' => 'super_admin']);
        $this->employeeUser = User::factory()->create(['role' => 'employee']);
    }

    public function test_policy_crud_versioning_assignment_and_audit_logs(): void
    {
        // Non-admin blocked
        $this->actingAs($this->employeeUser)
            ->get(route('admin.policies.index'))
            ->assertForbidden();

        // Create policy profile (v1)
        $this->actingAs($this->admin)
            ->post(route('admin.policies.store'), [
                'name' => 'Corp Web Policy',
                'platform' => 'windows',
                'blocked_urls' => "facebook.com\n*.tiktok.com",
                'disable_incognito' => '1',
            ])
            ->assertRedirect(route('admin.policies.index'));

        $profile = PolicyProfile::where('name', 'Corp Web Policy')->first();
        $this->assertNotNull($profile);
        $this->assertSame(1, $profile->version);
        $this->assertSame(['facebook.com', '*.tiktok.com'], $profile->settings['blocked_urls']);
        $this->assertTrue($profile->settings['disable_incognito']);
        $this->assertNotNull(AuditLog::where('action', 'policy.created')->first());

        // Update increments version to v2 and logs audit
        $this->actingAs($this->admin)
            ->patch(route('admin.policies.update', $profile), [
                'name' => 'Corp Web Policy',
                'blocked_urls' => 'facebook.com',
                'disable_incognito' => '1',
            ])
            ->assertRedirect(route('admin.policies.index'));

        $profile->refresh();
        $this->assertSame(2, $profile->version);
        $this->assertNotNull(AuditLog::where('action', 'policy.updated')->first());

        // Assign to zone, employee, and device (device > employee > location > zone)
        $zone = Zone::create(['name' => 'HQ']);
        $location = Location::create(['name' => 'Floor 1', 'zone_id' => $zone->id]);
        $employee = Employee::factory()->create();
        $plainToken = 'dvt_policy_test_token_123456';
        $device = Device::factory()->enrolled()->create([
            'platform' => 'windows',
            'employee_id' => $employee->id,
            'zone_id' => $zone->id,
            'location_id' => $location->id,
            'api_token_hash' => hash('sha256', $plainToken),
            'last_seen_at' => now(),
        ]);

        $this->actingAs($this->admin)
            ->post(route('admin.policies.assign', $profile), [
                'target_type' => 'zone',
                'target_id' => $zone->id,
            ])
            ->assertRedirect(route('admin.policies.index'));

        $this->assertNotNull(AuditLog::where('action', 'policy.assigned')->first());

        // Heartbeat delivers effective policy
        $hb = $this->withToken($plainToken)
            ->postJson(route('api.v1.devices.heartbeat'));

        $hb->assertOk()
            ->assertJsonPath('policy.id', $profile->id)
            ->assertJsonPath('policy.version', 2);

        // Device reports per-setting policy status
        $this->withToken($plainToken)
            ->postJson(route('api.v1.devices.policy-status'), [
                'policy_profile_id' => $profile->id,
                'version' => 2,
                'status' => 'applied',
                'setting_results' => [
                    'url_blocklist' => 'applied',
                    'disable_incognito' => 'applied',
                ],
            ])
            ->assertOk();

        $status = DevicePolicyStatus::where('device_id', $device->id)->first();
        $this->assertNotNull($status);
        $this->assertSame('applied', $status->status);
        $this->assertSame(2, $status->applied_version);

        // Delete profile logs audit
        $this->actingAs($this->admin)
            ->delete(route('admin.policies.destroy', $profile))
            ->assertRedirect(route('admin.policies.index'));

        $this->assertNotNull(AuditLog::where('action', 'policy.deleted')->first());
    }
}
