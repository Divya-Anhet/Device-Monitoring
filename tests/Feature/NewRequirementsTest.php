<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Device;
use App\Models\Employee;
use App\Models\ScreenSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NewRequirementsTest extends TestCase
{
    use RefreshDatabase;

    public function test_asset_code_can_be_assigned_validated_unique_and_searched(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $employee = Employee::create([
            'employee_id' => 'EMP-950',
            'name' => 'Asset Tester',
            'email' => 'asset@example.com',
            'department' => 'IT',
            'designation' => 'Engineer',
            'status' => 'active',
            'joining_date' => '2026-01-01',
        ]);

        $zones = config('zones');
        $zoneName = array_key_first($zones);
        $locationName = $zones[$zoneName][0];

        $this->actingAs($admin)
            ->post(route('admin.devices.store'), [
                'employee_id' => $employee->id,
                'name' => 'Laptop-Asset-1',
                'asset_code' => 'AST-00123',
                'platform' => 'windows',
                'zone' => $zoneName,
                'location' => $locationName,
            ])
            ->assertRedirect();

        $device = Device::where('asset_code', 'AST-00123')->first();
        $this->assertNotNull($device);

        // Duplicate asset_code must be rejected
        $this->actingAs($admin)
            ->post(route('admin.devices.store'), [
                'employee_id' => $employee->id,
                'name' => 'Laptop-Asset-2',
                'asset_code' => 'AST-00123',
                'platform' => 'windows',
                'zone' => $zoneName,
                'location' => $locationName,
            ])
            ->assertSessionHasErrors('asset_code');

        // Searchable and visible on index & show
        $this->actingAs($admin)
            ->get(route('admin.devices.index', ['search' => 'AST-00123']))
            ->assertOk()
            ->assertSee('AST-00123');

        $this->actingAs($admin)
            ->get(route('admin.devices.show', $device))
            ->assertOk()
            ->assertSee('AST-00123');
    }

    public function test_admin_can_edit_or_clear_an_optional_asset_code(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $device = Device::factory()->enrolled()->create(['asset_code' => 'OLD-001']);
        Device::factory()->enrolled()->create(['asset_code' => 'TAKEN-001']);
        $url = route('admin.devices.asset-code.update', $device);

        $this->patch($url, ['asset_code' => 'NEW-001'])->assertRedirect(route('admin.login'));
        $this->actingAs($admin)->patch($url, ['asset_code' => 'TAKEN-001'])
            ->assertSessionHasErrorsIn('assetCode', ['asset_code']);
        $this->assertSame('OLD-001', $device->fresh()->asset_code);

        $this->patch($url, ['asset_code' => 'NEW-001'])->assertRedirect(route('admin.devices.show', $device));
        $this->get(route('admin.devices.show', $device))->assertOk()->assertSee('NEW-001');

        $this->patch($url, ['asset_code' => ''])->assertRedirect();
        $this->assertNull($device->fresh()->asset_code);
    }

    public function test_super_admin_can_request_screen_view_without_consent_and_agent_receives_flag(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $employee = Employee::create([
            'employee_id' => 'EMP-951',
            'name' => 'Screen Tester',
            'email' => 'screen@example.com',
            'department' => 'IT',
            'designation' => 'Analyst',
            'status' => 'active',
            'joining_date' => '2026-01-01',
        ]);

        $token = 'dvt_screen_bypass_token_12345';
        $device = Device::create([
            'device_uid' => 'DEV-SCR95100',
            'employee_id' => $employee->id,
            'name' => 'Screen-Laptop',
            'platform' => 'windows',
            'status' => 'enrolled',
            'api_token_hash' => hash('sha256', $token),
            'enrolled_at' => now(),
            'last_seen_at' => now(),
        ]);

        $this->actingAs($admin)
            ->post(route('admin.devices.screen-sessions.store', $device), [
                'requires_consent' => '0',
            ])
            ->assertRedirect();

        $session = ScreenSession::where('device_id', $device->id)->first();
        $this->assertNotNull($session);
        $this->assertFalse($session->requires_consent);

        $audit = AuditLog::where('action', 'screen.request')->latest('id')->first();
        $this->assertTrue((bool) ($audit->meta['consent_bypassed_by_admin'] ?? false));

        // Heartbeat exposes requires_consent = false
        $this->withToken($token)
            ->postJson('/api/v1/devices/heartbeat', [])
            ->assertOk()
            ->assertJsonPath('screen_session.requires_consent', false);

        // Agent responds with admin_bypass mode
        $this->withToken($token)
            ->postJson("/api/v1/devices/screen-sessions/{$session->id}/respond", [
                'allow' => true,
                'consent_mode' => 'admin_bypass',
            ])
            ->assertOk()
            ->assertJsonPath('status', 'active');
    }

    public function test_agent_uninstall_goodbye_notifies_dashboard_and_can_be_acknowledged(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $employee = Employee::create([
            'employee_id' => 'EMP-952',
            'name' => 'Uninstall Tester',
            'email' => 'uninstall@example.com',
            'department' => 'Sales',
            'designation' => 'Rep',
            'status' => 'active',
            'joining_date' => '2026-01-01',
        ]);

        $token = 'dvt_uninstall_token_12345';
        $device = Device::create([
            'device_uid' => 'DEV-UNI95200',
            'employee_id' => $employee->id,
            'name' => 'Sales-Laptop',
            'platform' => 'windows',
            'status' => 'enrolled',
            'api_token_hash' => hash('sha256', $token),
            'enrolled_at' => now(),
            'last_seen_at' => now(),
        ]);

        $this->withToken($token)
            ->postJson('/api/v1/devices/uninstall')
            ->assertOk();

        $device->refresh();
        $this->assertNotNull($device->uninstalled_at);
        $this->assertNull($device->api_token_hash);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'device_uninstalled',
            'target_id' => $device->id,
        ]);

        // Dashboard shows alert
        $this->actingAs($admin)
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('Agent Uninstall Alert')
            ->assertSee('Sales-Laptop');

        // Admin acknowledges alert
        $this->actingAs($admin)
            ->post(route('admin.devices.acknowledge-uninstall', $device))
            ->assertRedirect();

        $this->actingAs($admin)
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertDontSee('Agent Uninstall Alert');
    }
}
