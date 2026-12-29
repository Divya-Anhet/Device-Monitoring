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

    public function test_browser_queue_scope_survives_credential_rotation_but_blocks_reassignment(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $firstEmployee = Employee::factory()->create(['status' => 'active']);
        $nextEmployee = Employee::factory()->create(['status' => 'active']);
        $device = Device::factory()->enrolled()->create([
            'platform' => 'android', 'employee_id' => $firstEmployee->id, 'api_token_hash' => hash('sha256', 'initial-device-token'),
        ]);
        $browser = "/api/v1/devices/{$device->device_uid}/browser-activity";
        $issue = route('admin.devices.browser.issue-token', $device);
        $this->actingAs($admin)->post($issue)->assertRedirect();
        $previousKey = session('browser_token');
        $bound = $this->withToken($previousKey)->postJson($browser, ['events' => []])->assertNoContent();
        $scope = $bound->headers->get('X-Browser-Queue-Scope');
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', (string) $scope);

        $this->post(route('admin.devices.reset-enrollment', $device))->assertRedirect();
        $code = session('plain_enrollment_token');
        $this->postJson($browser, ['events' => []])->assertUnauthorized();
        $this->postJson('/api/v1/devices/enroll', [
            'enrollment_token' => $code, 'platform' => 'android', 'hardware_uuid' => $device->hardware_uuid ?? 'browser-qa-hardware',
            'os_name' => 'Android', 'os_version' => '14', 'accepted_consent' => true,
        ])->assertOk();
        $this->post($issue)->assertRedirect();
        $newKey = session('browser_token');
        $this->withToken($newKey)->postJson($browser, ['events' => []])
            ->assertNoContent()->assertHeader('X-Browser-Queue-Scope', $scope);

        $event = [
            'event_id' => (string) Str::uuid(),
            'type' => 'visit',
            'occurred_at' => now()->utc()->format('Y-m-d\TH:i:s.v\Z'),
            'url' => 'https://portal.example.test/queued',
        ];
        $this->withHeader('X-Browser-Queue-Scope', $scope)->postJson($browser, ['events' => [$event]])->assertNoContent();
        $this->assertDatabaseHas('device_browser_events', ['event_id' => $event['event_id'], 'employee_id' => $firstEmployee->id]);

        $this->post(route('admin.devices.reassign', $device), ['employee_id' => $nextEmployee->id])->assertRedirect();
        $this->post($issue)->assertRedirect();
        $this->withToken(session('browser_token'))->postJson($browser, ['events' => [$event]])->assertConflict();
        $this->assertDatabaseMissing('device_browser_events', ['event_id' => $event['event_id'], 'employee_id' => $nextEmployee->id]);
    }

    public function test_work_browser_and_shared_downloads_sources_and_permission_status(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $employee = Employee::factory()->create(['status' => 'active']);
        $device = Device::factory()->enrolled()->create([
            'employee_id' => $employee->id,
            'platform' => 'android',
            'api_token_hash' => hash('sha256', 'dvt_android_sources_test_01'),
            'capabilities' => [
                'shared_downloads_permission' => false,
                'external_chrome_history_supported' => false,
            ],
        ]);

        $this->actingAs($admin)
            ->post(route('admin.devices.browser.issue-token', $device))
            ->assertRedirect();
        $browserToken = session('browser_token');

        $nowIsoMs = now()->utc()->format('Y-m-d\TH:i:s.v\Z');
        $sharedEventId = (string) Str::uuid();

        $payload = [
            'events' => [
                [
                    'event_id' => (string) Str::uuid(),
                    'type' => 'visit',
                    'source' => 'work_browser',
                    'occurred_at' => $nowIsoMs,
                    'url' => 'https://portal.example.com/docs',
                    'page_title' => 'Employee Portal Docs',
                ],
                [
                    'event_id' => (string) Str::uuid(),
                    'type' => 'download',
                    'source' => 'work_browser',
                    'occurred_at' => $nowIsoMs,
                    'file_name' => 'handbook.pdf',
                    'download_url' => 'https://portal.example.com/files/handbook.pdf',
                    'mime_type' => 'application/pdf',
                    'file_size' => 204800,
                    'download_status' => 'completed',
                ],
                [
                    'event_id' => (string) Str::uuid(),
                    'type' => 'download',
                    'source' => 'work_browser',
                    'occurred_at' => $nowIsoMs,
                    'file_name' => 'broken.zip',
                    'download_url' => 'https://portal.example.com/files/broken.zip',
                    'download_status' => 'failed',
                ],
                [
                    'event_id' => $sharedEventId,
                    'type' => 'download',
                    'source' => 'shared_downloads',
                    'occurred_at' => $nowIsoMs,
                    'file_name' => 'shared_invoice.pdf',
                    'mime_type' => 'application/pdf',
                    'file_size' => 51200,
                    'download_status' => 'completed',
                ],
            ],
        ];

        $this->withToken($browserToken)
            ->postJson("/api/v1/devices/{$device->device_uid}/browser-activity", $payload)
            ->assertNoContent();

        // Duplicate shared_downloads event_id is ignored
        $this->withToken($browserToken)
            ->postJson("/api/v1/devices/{$device->device_uid}/browser-activity", [
                'events' => [$payload['events'][3]],
            ])
            ->assertNoContent();

        $this->assertDatabaseCount('device_browser_events', 4);

        // Permission required & unsupported Chrome history displayed clearly
        $this->actingAs($admin)
            ->get(route('admin.devices.browser', ['device' => $device, 'type' => 'visit']))
            ->assertOk()
            ->assertSee('Employee Portal Docs')
            ->assertSee('Unsupported (Not Collected)')
            ->assertSee('Permission Required')
            ->assertDontSee('Chrome Downloads');

        // Shared Downloads filter shows shared_invoice.pdf under Shared Downloads Folder
        $this->actingAs($admin)
            ->get(route('admin.devices.browser', ['device' => $device, 'type' => 'download', 'source' => 'shared_downloads']))
            ->assertOk()
            ->assertSee('shared_invoice.pdf')
            ->assertSee('Shared Downloads Folder')
            ->assertDontSee('handbook.pdf');

        // Permission granted updates dashboard status
        $device->update(['capabilities' => ['shared_downloads_permission' => true]]);
        $this->actingAs($admin)
            ->get(route('admin.devices.browser', ['device' => $device, 'type' => 'download']))
            ->assertOk()
            ->assertSee('Storage Permission Granted')
            ->assertSee('Failed');
    }
}
