<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class MobileBrowserActivityTest extends TestCase
{
    use RefreshDatabase;

    public function test_android_work_browser_reports_after_admin_issues_key_and_stops_after_revocation(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $employee = Employee::create([
            'employee_id' => 'EMP-980',
            'name' => 'Mobile User',
            'email' => 'mobile@example.com',
            'department' => 'Field',
            'designation' => 'Associate',
            'status' => 'active',
            'joining_date' => '2026-01-01',
        ]);

        $deviceToken = 'dvt_android_browser_test_token_12345';
        $device = Device::create([
            'device_uid' => 'DEV-ANDR9801',
            'employee_id' => $employee->id,
            'name' => 'Pixel-8-Field',
            'platform' => 'android',
            'status' => 'enrolled',
            'api_token_hash' => hash('sha256', $deviceToken),
            'enrolled_at' => now(),
            'last_seen_at' => now(),
        ]);

        $this->withToken($deviceToken)->postJson("/api/v1/devices/{$device->device_uid}/browser-activity", ['events' => []])
            ->assertUnauthorized();

        $this->actingAs($admin)
            ->post(route('admin.devices.browser.issue-token', $device))
            ->assertRedirect(route('admin.devices.browser', $device));
        $browserToken = session('browser_token');
        $this->assertStringStartsWith('browser_', $browserToken);

        // The work browser uploads a visit and a completed download using the delegated key.
        $nowIsoMs = now()->utc()->format('Y-m-d\TH:i:s.v\Z');

        $this->withToken($browserToken)
            ->postJson("/api/v1/devices/{$device->device_uid}/browser-activity", [
                'events' => [
                    [
                        'event_id' => (string) Str::uuid(),
                        'type' => 'visit',
                        'occurred_at' => $nowIsoMs,
                        'url' => 'https://developer.android.com/guide',
                    ],
                    [
                        'event_id' => (string) Str::uuid(),
                        'type' => 'download',
                        'occurred_at' => $nowIsoMs,
                        'file_name' => 'android_field_guide.pdf',
                    ],
                ],
            ])
            ->assertNoContent();

        // 3. Admin views both tabs on /admin/devices/{id}/browser
        $this->actingAs($admin)
            ->get(route('admin.devices.browser', ['device' => $device, 'type' => 'visit']))
            ->assertOk()
            ->assertSee('https://developer.android.com/guide');

        $this->actingAs($admin)
            ->get(route('admin.devices.browser', ['device' => $device, 'type' => 'download']))
            ->assertOk()
            ->assertSee('android_field_guide.pdf')
            ->assertSee('pdf');

        $this->delete(route('admin.devices.browser.revoke-token', $device))->assertRedirect();
        $this->withToken($browserToken)->postJson("/api/v1/devices/{$device->device_uid}/browser-activity", ['events' => []])
            ->assertUnauthorized();
    }
}
