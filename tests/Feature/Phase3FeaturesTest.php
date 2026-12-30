<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\DeviceActivity;
use App\Models\DeviceAssignment;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class Phase3FeaturesTest extends TestCase
{
    use RefreshDatabase;

    protected User $adminUser;
    protected Employee $employee;
    protected Device $device;

    protected function setUp(): void
    {
        parent::setUp();

        $this->adminUser = User::factory()->create([
            'role' => 'super_admin',
        ]);

        $this->employee = Employee::factory()->create();

        $this->device = Device::factory()->enrolled()->create([
            'employee_id' => $this->employee->id,
            'platform' => 'windows',
            'last_seen_at' => now()->subSeconds(10),
            'battery_level' => 84,
            'battery_status' => 'Discharging',
            'ram_total' => '16.0 GB',
            'ram_used' => '8.5 GB',
            'storage_total' => '512.0 GB',
            'storage_used' => '210.0 GB',
            'locked_state' => false,
        ]);
    }

    public function test_app_usage_report_excludes_system_processes(): void
    {
        DeviceActivity::factory()->create([
            'device_id' => $this->device->id,
            'type' => 'app_focus',
            'app_name' => 'Google Chrome',
            'process_name' => 'chrome.exe',
            'duration_seconds' => 300,
        ]);

        $ignored = [
            ['app_name' => 'LockApp.exe', 'process_name' => 'LockApp.exe.exe'],
            ['app_name' => 'LogonUI.exe', 'process_name' => 'LogonUI.exe'],
            ['app_name' => 'SearchHost.exe', 'process_name' => 'SearchHost.exe.exe'],
            ['app_name' => 'ShellExperienceHost.exe', 'process_name' => 'ShellExperienceHost.exe'],
            ['app_name' => 'StartMenuExperienceHost.exe', 'process_name' => 'StartMenuExperienceHost.exe'],
            ['app_name' => 'TextInputHost.exe', 'process_name' => 'TextInputHost.exe'],
        ];

        foreach ($ignored as $row) {
            DeviceActivity::factory()->create([
                'device_id' => $this->device->id,
                'type' => 'app_focus',
                'app_name' => $row['app_name'],
                'process_name' => $row['process_name'],
                'duration_seconds' => 120,
            ]);
        }

        $response = $this->actingAs($this->adminUser)
            ->get(route('admin.reports.app-usage'));

        $response->assertOk();
        $response->assertSee('Google Chrome');
        $response->assertSee('chrome.exe');

        foreach ($ignored as $row) {
            $response->assertDontSee($row['app_name']);
            $response->assertDontSee($row['process_name']);
            // Existing rows must NOT be deleted from DB
            $this->assertDatabaseHas('device_activities', [
                'device_id' => $this->device->id,
                'process_name' => $row['process_name'],
            ]);
        }
    }

    public function test_app_usage_normalizes_malformed_double_exe_process_names(): void
    {
        DeviceActivity::factory()->create([
            'device_id' => $this->device->id,
            'type' => 'app_focus',
            'app_name' => 'Notepad',
            'process_name' => 'Notepad.exe.exe',
            'duration_seconds' => 90,
        ]);

        $response = $this->actingAs($this->adminUser)
            ->get(route('admin.reports.app-usage'));

        $response->assertOk();
        $response->assertSee('Notepad');
        $response->assertSee('Notepad.exe');
        $response->assertDontSee('Notepad.exe.exe');
    }

    public function test_login_logout_report_calculates_durations_and_shows_dash_for_open(): void
    {
        $base = now()->startOfMinute();

        // Closed login with stored duration_seconds = 0 -> must compute 01:01:05 from started_at/ended_at
        DeviceActivity::factory()->create([
            'device_id' => $this->device->id,
            'type' => 'login',
            'windows_username' => 'alice',
            'started_at' => $base->copy()->subHours(5),
            'ended_at' => $base->copy()->subHours(5)->addSeconds(3665),
            'duration_seconds' => 0,
        ]);

        // Open login -> must display '-'
        DeviceActivity::factory()->create([
            'device_id' => $this->device->id,
            'type' => 'login',
            'windows_username' => 'bob',
            'started_at' => $base->copy()->subHours(3),
            'ended_at' => null,
            'duration_seconds' => null,
        ]);

        // Paired lock + unlock (5 minutes 30 seconds apart) -> must compute 00:05:30
        DeviceActivity::factory()->create([
            'device_id' => $this->device->id,
            'type' => 'lock',
            'windows_username' => 'bob',
            'started_at' => $base->copy()->subHours(2),
            'ended_at' => null,
            'duration_seconds' => null,
        ]);

        DeviceActivity::factory()->create([
            'device_id' => $this->device->id,
            'type' => 'unlock',
            'windows_username' => 'bob',
            'started_at' => $base->copy()->subHours(2)->addSeconds(330),
            'ended_at' => null,
            'duration_seconds' => null,
        ]);

        $response = $this->actingAs($this->adminUser)
            ->get(route('admin.reports.login-logout'));

        $response->assertOk();
        $response->assertSee('01:01:05');
        $response->assertSee('00:05:30');
        $this->assertMatchesRegularExpression('/<td[^>]*>\s*-\s*<\/td>/', $response->getContent());

        // Ensure stored rows were NOT mutated
        $this->assertDatabaseHas('device_activities', [
            'device_id' => $this->device->id,
            'type' => 'login',
            'windows_username' => 'alice',
            'duration_seconds' => 0,
        ]);
    }

    public function test_windows_heartbeat_replaces_old_history_and_expires_foreground(): void
    {
        $token = 'dvt_windows_foreground_regression';
        $this->device->update(['api_token_hash' => hash('sha256', $token)]);
        DeviceActivity::factory()->create([
            'device_id' => $this->device->id,
            'type' => 'app_focus',
            'app_name' => 'WhatsApp.Root',
            'started_at' => now()->subDays(2),
            'ended_at' => now()->subDays(2)->addMinute(),
        ]);
        $live = route('admin.devices.live', $this->device);
        $heartbeat = '/api/v1/devices/heartbeat';
        $this->actingAs($this->adminUser)->getJson($live)->assertJsonPath('current_app', null);
        foreach (['Notepad', 'Calculator'] as $app) {
            $this->withToken($token)->postJson($heartbeat, [
                'windows_foreground' => ['app_name' => $app, 'window_title' => "$app QA", 'started_at' => now()->toIso8601String()],
                'battery_level' => 85,
            ])->assertOk();
            $this->getJson($live)->assertJsonPath('current_app.app_name', $app)->assertJsonPath('battery.level', 85);
        }

        $this->travel(20)->seconds();
        $this->postJson($heartbeat, ['battery_level' => 86])->assertOk();
        $this->getJson($live)->assertJsonPath('is_online', true)->assertJsonPath('current_app', null);
        $this->postJson($heartbeat, ['windows_foreground' => null])->assertOk();
        $this->getJson($live)->assertJsonPath('current_app', null);
    }

    public function test_windows_usage_clips_overlaps_and_date_range_and_preserves_previous_employee(): void
    {
        config(['app.dashboard_timezone' => 'UTC']);
        $previous = Employee::factory()->create(['name' => 'Historical QA Employee']);
        DeviceAssignment::create([
            'device_id' => $this->device->id, 'employee_id' => $previous->id,
            'assigned_at' => '2026-01-01 12:00:00', 'ended_at' => '2026-01-02 04:00:00',
        ]);
        foreach ([
            ['Notepad', '2026-01-01 23:59:50', '2026-01-02 00:00:20'],
            ['Calculator', '2026-01-02 00:00:10', '2026-01-02 00:00:30'],
            ['UnclosedWindow', '2026-01-02 00:01:00', null],
        ] as [$app, $start, $end]) {
            DeviceActivity::factory()->create([
                'device_id' => $this->device->id, 'type' => 'app_focus', 'app_name' => $app,
                'process_name' => "$app.exe", 'started_at' => $start, 'ended_at' => $end, 'duration_seconds' => 9999,
            ]);
        }

        $response = $this->actingAs($this->adminUser)->get(route('admin.reports.app-usage', [
            'device_id' => $this->device->id, 'employee_id' => $previous->id,
            'start_date' => '2026-01-02', 'end_date' => '2026-01-02',
        ]))->assertOk()->assertSee($previous->name)->assertDontSee('UnclosedWindow');
        $rows = $response->viewData('records')->getCollection()->keyBy('app_name');
        $this->assertCount(2, $rows);
        $this->assertSame(10, (int) $rows['Notepad']->total_duration_seconds);
        $this->assertSame(20, (int) $rows['Calculator']->total_duration_seconds);
    }

    public function test_android_device_detail_current_activity_card_states(): void
    {
        $this->device->update(['platform' => 'android']);
        // 1. Empty state -> "No activity yet"
        $emptyResponse = $this->actingAs($this->adminUser)
            ->get(route('admin.devices.show', $this->device));

        $emptyResponse->assertOk();
        $emptyResponse->assertSee('No activity yet');

        // 2. Active app_focus with > 80-char window title -> truncated to 80 chars + "..."
        $longTitle = str_repeat('X', 120);
        DeviceActivity::factory()->create([
            'device_id' => $this->device->id,
            'type' => 'app_focus',
            'app_name' => 'Visual Studio Code',
            'process_name' => 'Code.exe',
            'window_title' => $longTitle,
            'started_at' => now()->subMinute(),
            'ended_at' => null,
        ]);

        $activeResponse = $this->actingAs($this->adminUser)
            ->get(route('admin.devices.show', $this->device));

        $activeResponse->assertOk();
        $activeResponse->assertSee('Visual Studio Code');
        $activeResponse->assertSee('Active');
        $activeResponse->assertSee(str_repeat('X', 80) . '...');
        $activeResponse->assertDontSee($longTitle);

        // 3. Idle state when latest activity is idle_start
        DeviceActivity::factory()->create([
            'device_id' => $this->device->id,
            'type' => 'idle_start',
            'started_at' => now(),
            'ended_at' => null,
        ]);

        $idleResponse = $this->actingAs($this->adminUser)
            ->get(route('admin.devices.show', $this->device));

        $idleResponse->assertOk();
        $idleResponse->assertSee('Idle');
    }

    public function test_device_live_endpoint_returns_expected_json_and_auth_rules(): void
    {
        $this->device->update(['capabilities' => ['windows_foreground' => [
            'app_name' => 'Google Chrome',
            'window_title' => 'Dashboard - Google Chrome',
            'started_at' => now()->subSeconds(20)->toIso8601String(),
            'received_at' => now()->toIso8601String(),
        ]]]);

        // Guest -> 302 redirect to login
        $this->get(route('admin.devices.live', $this->device))
            ->assertRedirect(route('admin.login'));

        // Non-admin -> 403
        $nonAdmin = User::factory()->create(['role' => 'user']);
        $this->actingAs($nonAdmin)
            ->get(route('admin.devices.live', $this->device))
            ->assertStatus(403);

        // Unknown device -> 404
        $this->actingAs($this->adminUser)
            ->get('/admin/devices/999999/live')
            ->assertStatus(404);

        // Admin -> 200 with expected structure
        $res = $this->actingAs($this->adminUser)
            ->getJson(route('admin.devices.live', $this->device));

        $res->assertOk()
            ->assertJsonStructure([
                'status',
                'is_online',
                'locked_state',
                'last_seen_seconds_ago',
                'battery' => ['level', 'status'],
                'ram' => ['total', 'used'],
                'storage' => ['total', 'used'],
                'current_app' => ['app_name', 'window_title', 'started_at', 'status'],
                'idle_state',
            ])
            ->assertJson([
                'status' => 'Online',
                'is_online' => true,
                'locked_state' => false,
                'battery' => ['level' => 84, 'status' => 'Discharging'],
                'ram' => ['total' => '16.0 GB', 'used' => '8.5 GB'],
                'storage' => ['total' => '512.0 GB', 'used' => '210.0 GB'],
                'current_app' => [
                    'app_name' => 'Google Chrome',
                    'window_title' => 'Dashboard - Google Chrome',
                    'status' => 'Active',
                ],
                'idle_state' => 'Active',
            ]);

        // Locked state -> status 'Locked'
        $this->device->update(['locked_state' => true]);
        $this->actingAs($this->adminUser)
            ->getJson(route('admin.devices.live', $this->device))
            ->assertOk()
            ->assertJson(['status' => 'Locked']);

        // Offline state -> status 'Offline'
        $this->device->update(['last_seen_at' => now()->subMinutes(5)]);
        $this->actingAs($this->adminUser)
            ->getJson(route('admin.devices.live', $this->device))
            ->assertOk()
            ->assertJson(['status' => 'Offline', 'is_online' => false]);
    }
}
