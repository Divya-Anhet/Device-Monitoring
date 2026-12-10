<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class DeviceBrowserActivityTest extends TestCase
{
    use RefreshDatabase;

    public function test_scoped_browser_key_ingests_and_deduplicates_visits_and_downloads(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $device = Device::factory()->enrolled()->create();
        $other = Device::factory()->enrolled()->create();
        $browser = route('admin.devices.browser', $device);

        $this->actingAs($admin)->post(route('admin.devices.browser.issue-token', $device))
            ->assertRedirect($browser)->assertSessionHas('browser_token');
        $token = session('browser_token');
        $device->refresh();
        $this->assertNotSame($token, $device->browser_token_hash);
        $this->assertArrayNotHasKey('browser_token_hash', $device->toArray());

        $visit = [
            'event_id' => (string) Str::uuid(),
            'type' => 'visit',
            'occurred_at' => '2026-12-10T08:10:23.000Z',
            'url' => 'https://example.com/work',
        ];
        $download = [
            'event_id' => (string) Str::uuid(),
            'type' => 'download',
            'occurred_at' => '2026-12-10T08:11:23.000Z',
            'file_name' => 'report.PDF',
        ];
        $api = route('api.v1.devices.browser-activity', $device->device_uid);
        $payload = ['events' => [$visit, $download]];

        $this->postJson($api, $payload)->assertUnauthorized();
        $this->postJson(route('api.v1.devices.browser-activity', $other->device_uid), $payload, [
            'Authorization' => 'Bearer ' . $token,
        ])->assertUnauthorized();

        $headers = ['Authorization' => 'Bearer ' . $token];
        $this->postJson($api, ['events' => []])->assertUnauthorized();
        $this->postJson($api, ['events' => []], $headers)->assertNoContent();
        $this->assertDatabaseCount('device_browser_events', 0);
        $this->postJson($api, ['events' => [array_replace($visit, ['url' => 'https://example.com/?secret=1'])]], $headers)
            ->assertUnprocessable();
        $this->postJson($api, ['events' => [array_replace($download, ['file_name' => 'C:\\private\\report.PDF'])]], $headers)
            ->assertUnprocessable();
        $this->postJson($api, $payload, $headers)->assertNoContent();
        $this->postJson($api, $payload, $headers)->assertNoContent();
        $this->assertDatabaseCount('device_browser_events', 2);
        $this->assertDatabaseHas('device_browser_events', [
            'device_id' => $device->id,
            'employee_id' => $device->employee_id,
            'file_name' => 'report.PDF',
            'file_extension' => 'pdf',
        ]);

        $this->get($browser)->assertOk()
            ->assertSee('https://example.com/work')
            ->assertSee('datetime="2026-12-10T08:10:23+00:00"', false)
            ->assertDontSee('report.PDF');
        $this->get($browser . '?type=download')->assertOk()
            ->assertSee('report.PDF')
            ->assertSee('datetime="2026-12-10T08:11:23+00:00"', false)
            ->assertDontSee('https://example.com/work');

        $employee = Employee::factory()->create(['status' => 'active']);
        $this->post(route('admin.devices.reassign', $device), ['employee_id' => $employee->id])->assertRedirect();
        $this->assertNull($device->fresh()->browser_token_hash);
        $this->postJson($api, $payload, $headers)->assertUnauthorized();
        $this->assertDatabaseHas('device_browser_events', ['employee_id' => $device->employee_id]);
    }

    public function test_placement_can_be_assigned_to_an_existing_device_in_the_dashboard(): void
    {
        $device = Device::factory()->enrolled()->create();
        $url = route('admin.devices.placement', $device);

        $this->patch($url, ['zone' => 'North', 'location' => 'Floor 2'])->assertRedirect(route('admin.login'));
        $this->actingAs(User::factory()->create(['role' => 'super_admin']));
        $this->patch($url, ['zone' => 'North', 'location' => 'Floor 2'])->assertRedirect();
        $this->get(route('admin.devices.show', $device))->assertOk()->assertSee('North')->assertSee('Floor 2');
        $this->assertDatabaseHas('devices', ['id' => $device->id, 'zone' => 'North', 'location' => 'Floor 2']);
    }
}
