<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\Employee;
use App\Models\Location;
use App\Models\User;
use App\Models\Zone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PlacementMasterTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_admins_can_manage_placement_masters(): void
    {
        $zones = route('admin.masters.zones');
        $locations = route('admin.masters.locations');

        $this->get($zones)->assertRedirect(route('admin.login'));
        $this->actingAs(User::factory()->create(['role' => 'employee']));
        $this->get($locations)->assertForbidden();
        $this->post(route('admin.masters.zones.store'), ['name' => 'North'])->assertForbidden();
    }

    public function test_master_records_are_used_through_the_enrollment_handshake(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'super_admin']));
        $employee = Employee::factory()->create();
        $this->get(route('admin.devices.create'))->assertOk()
            ->assertSee('id="zone"', false)->assertSee('id="location"', false);

        $this->post(route('admin.masters.zones.store'), ['name' => 'North'])->assertRedirect(route('admin.masters.zones'));
        $this->post(route('admin.masters.zones.store'), ['name' => 'North'])->assertSessionHasErrors('name');
        $zone = Zone::where('name', 'North')->firstOrFail();
        $otherZone = Zone::create(['name' => 'South']);
        $this->post(route('admin.masters.locations.store'), ['zone_id' => $zone->id, 'name' => 'Building A'])
            ->assertRedirect(route('admin.masters.locations'));
        $locationsPage = $this->get(route('admin.masters.locations'))->assertOk();
        $this->assertSame(1, substr_count($locationsPage->getContent(), 'Location added.'));

        $location = Location::where('zone_id', $zone->id)->firstOrFail();
        $otherLocation = Location::create(['zone_id' => $otherZone->id, 'name' => 'Building A']);
        $this->post(route('admin.masters.locations.store'), ['zone_id' => $zone->id, 'name' => 'Building A'])
            ->assertSessionHasErrors('name');

        $this->get(route('admin.masters.zones'))->assertOk()->assertSee('North')->assertSee('South');
        $this->get(route('admin.masters.locations'))->assertOk()->assertSee('Building A');
        $this->get(route('admin.devices.create'))->assertOk()
            ->assertSee('id="zone_id"', false)->assertSee('id="location_id"', false)->assertSee('Building A');

        $provision = [
            'employee_id' => $employee->id,
            'name' => 'Workstation',
            'asset_code' => 'AST-WORKSTATION',
            'platform' => 'windows',
            'zone_id' => $zone->id,
            'location_id' => $location->id,
        ];
        $this->post(route('admin.devices.store'), array_replace($provision, ['location_id' => $otherLocation->id]))
            ->assertSessionHasErrors('location_id');
        $this->post(route('admin.devices.store'), array_replace($provision, ['zone_id' => null]))
            ->assertSessionHasErrors('zone_id');
        $this->post(route('admin.devices.store'), array_replace($provision, ['location_id' => null]))
            ->assertSessionHasErrors('location_id');

        $this->post(route('admin.devices.store'), array_diff_key($provision, ['asset_code' => true]))
            ->assertSessionHasErrors('asset_code')->assertSessionMissing('plain_enrollment_token');
        $this->post(route('admin.devices.store'), array_replace($provision, ['asset_code' => '   ']))
            ->assertSessionHasErrors('asset_code')->assertSessionMissing('plain_enrollment_token');

        $this->post(route('admin.devices.store'), $provision)->assertRedirect()->assertSessionHas('plain_enrollment_token');
        $device = Device::where('name', 'Workstation')->firstOrFail();
        $this->postJson(route('api.v1.devices.enroll'), [
            'enrollment_token' => session('plain_enrollment_token'),
            'hardware_uuid' => 'HW-MASTER-TEST-01',
            'platform' => 'windows',
            'os_name' => 'Windows 11',
            'os_version' => '23H2',
        ])->assertOk()->assertJsonPath('status', 'enrolled');
        $this->assertDatabaseHas('devices', [
            'id' => $device->id,
            'status' => 'enrolled',
            'zone_id' => $zone->id,
            'location_id' => $location->id,
        ]);

        $this->get(route('admin.masters.locations', ['edit' => $location->id]))->assertOk()->assertSee('Edit location');
        $this->patch(route('admin.masters.zones.update', $zone), ['name' => 'North Campus'])->assertRedirect();
        $this->patch(route('admin.masters.locations.update', $location), ['name' => 'Head Office'])->assertRedirect();
        $this->get(route('admin.devices.create'))->assertOk()->assertSee('North Campus')->assertSee('Head Office');
        $this->get(route('admin.devices.show', $device))->assertOk()
            ->assertSeeInOrder(['Zone', 'North Campus', 'Location', 'Head Office'])
            ->assertDontSee('name="zone_id"', false)->assertDontSee('name="location_id"', false);
        $this->assertDatabaseHas('devices', ['id' => $device->id, 'zone_id' => $zone->id, 'location_id' => $location->id]);

        $legacy = Device::factory()->enrolled()->create(['zone' => 'Chennai', 'location' => 'Head Office']);
        $this->get(route('admin.dashboard', ['zone' => 'North Campus', 'location' => 'Head Office']))->assertOk()
            ->assertViewHas('devices', fn ($devices) => $devices->getCollection()->modelKeys() === [$device->id]);
        $this->get(route('admin.dashboard', ['zone' => 'Chennai', 'location' => 'Head Office']))->assertOk()
            ->assertViewHas('devices', fn ($devices) => $devices->getCollection()->modelKeys() === [$legacy->id]);
    }

    public function test_device_details_show_legacy_placement_and_mark_missing_values_unassigned(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'super_admin']));
        $device = Device::factory()->enrolled()->create([
            'zone' => null,
            'location' => 'Legacy office',
        ]);

        $this->get(route('admin.devices.show', $device))->assertOk()
            ->assertSeeInOrder(['Zone', 'Unassigned', 'Location', 'Legacy office'])
            ->assertDontSee('name="zone_id"', false)->assertDontSee('name="location_id"', false);
    }
}
