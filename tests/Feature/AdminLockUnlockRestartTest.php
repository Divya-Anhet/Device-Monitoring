<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Device;
use App\Models\DeviceActivity;
use App\Models\DeviceCommand;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminLockUnlockRestartTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $nonAdmin;
    private Device $onlineDevice;
    private string $plainToken;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create([
            'name' => 'Security Admin',
            'role' => 'super_admin',
        ]);

        $this->nonAdmin = User::factory()->create([
            'name' => 'Standard User',
            'role' => 'employee',
        ]);

        $this->plainToken = 'dvt_lock_test_token_123456';
        $this->onlineDevice = Device::factory()->enrolled()->create([
            'platform' => 'windows',
            'api_token_hash' => hash('sha256', $this->plainToken),
            'last_seen_at' => now(),
            'locked_state' => false,
            'admin_locked' => false,
        ]);
    }

    public function test_guest_and_non_admin_cannot_issue_lock_unlock_or_restart_commands(): void
    {
        foreach (['lock', 'unlock', 'restart'] as $type) {
            $this->post(route('admin.devices.commands.store', $this->onlineDevice), ['type' => $type])
                ->assertRedirect('/admin/login');
        }

        foreach (['lock', 'unlock', 'restart'] as $type) {
            $this->actingAs($this->nonAdmin)
                ->post(route('admin.devices.commands.store', $this->onlineDevice), ['type' => $type])
                ->assertForbidden();
        }
    }

    public function test_admin_lock_unlock_and_restart_state_transitions_and_audit_logs(): void
    {
        // 1. Admin issues lock
        $this->actingAs($this->admin)
            ->post(route('admin.devices.commands.store', $this->onlineDevice), ['type' => 'lock'])
            ->assertRedirect()
            ->assertSessionHas('status');

        $this->onlineDevice->refresh();
        $this->assertTrue($this->onlineDevice->admin_locked);
        $this->assertNotNull($this->onlineDevice->admin_locked_at);
        $this->assertEquals($this->admin->id, $this->onlineDevice->admin_locked_by);

        $this->assertDatabaseHas('device_commands', [
            'device_id' => $this->onlineDevice->id,
            'type' => 'lock',
            'status' => 'pending',
        ]);

        $lockAudit = AuditLog::where('action', 'device.lock')->first();
        $this->assertNotNull($lockAudit);
        $this->assertSame('Device locked by admin', $lockAudit->action_label);
        $this->assertSame('Security Admin', $lockAudit->meta['admin_name'] ?? null);

        // 2. Duplicate lock while already admin_locked is rejected
        $this->actingAs($this->admin)
            ->post(route('admin.devices.commands.store', $this->onlineDevice), ['type' => 'lock'])
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertEquals(1, DeviceCommand::where('device_id', $this->onlineDevice->id)->where('type', 'lock')->count());

        // 3. Heartbeat reflects admin_locked=true and lock_message
        $hbLocked = $this->withToken($this->plainToken)
            ->postJson(route('api.v1.devices.heartbeat'));

        $hbLocked->assertOk()
            ->assertJson([
                'admin_locked' => true,
                'lock_message' => 'This device has been locked by your administrator',
            ]);

        // 4. Admin issues unlock
        $this->actingAs($this->admin)
            ->post(route('admin.devices.commands.store', $this->onlineDevice), ['type' => 'unlock'])
            ->assertRedirect()
            ->assertSessionHas('status');

        $this->onlineDevice->refresh();
        $this->assertFalse($this->onlineDevice->admin_locked);
        $this->assertNull($this->onlineDevice->admin_locked_at);
        $this->assertNull($this->onlineDevice->admin_locked_by);

        $unlockAudit = AuditLog::where('action', 'device.unlock')->first();
        $this->assertNotNull($unlockAudit);
        $this->assertSame('Device unlocked by admin', $unlockAudit->action_label);
        $this->assertSame('Security Admin', $unlockAudit->meta['admin_name'] ?? null);

        // 5. Unlock while not admin_locked is rejected
        $this->actingAs($this->admin)
            ->post(route('admin.devices.commands.store', $this->onlineDevice), ['type' => 'unlock'])
            ->assertRedirect()
            ->assertSessionHas('error');

        // 6. Heartbeat now reflects admin_locked=false
        $hbUnlocked = $this->withToken($this->plainToken)
            ->postJson(route('api.v1.devices.heartbeat'));

        $hbUnlocked->assertOk()
            ->assertJson([
                'admin_locked' => false,
            ]);

        // 7. Admin issues restart (does not mutate admin_locked)
        $this->actingAs($this->admin)
            ->post(route('admin.devices.commands.store', $this->onlineDevice), ['type' => 'restart'])
            ->assertRedirect()
            ->assertSessionHas('status');

        $this->onlineDevice->refresh();
        $this->assertFalse($this->onlineDevice->admin_locked);

        $restartAudit = AuditLog::where('action', 'device.restart')->first();
        $this->assertNotNull($restartAudit);
        $this->assertSame('Device restart requested', $restartAudit->action_label);
        $this->assertSame('Security Admin', $restartAudit->meta['admin_name'] ?? null);

        // 8. Duplicate pending restart is rejected
        $this->actingAs($this->admin)
            ->post(route('admin.devices.commands.store', $this->onlineDevice), ['type' => 'restart'])
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertEquals(1, DeviceCommand::where('device_id', $this->onlineDevice->id)->where('type', 'restart')->count());
    }

    public function test_commands_are_rejected_for_offline_pending_and_revoked_devices(): void
    {
        $offlineDevice = Device::factory()->enrolled()->create([
            'last_seen_at' => now()->subMinutes(10),
        ]);
        $pendingDevice = Device::factory()->create(['status' => 'pending']);
        $revokedDevice = Device::factory()->revoked()->create();

        foreach ([$offlineDevice, $pendingDevice, $revokedDevice] as $target) {
            foreach (['lock', 'restart'] as $type) {
                $this->actingAs($this->admin)
                    ->post(route('admin.devices.commands.store', $target), ['type' => $type])
                    ->assertRedirect()
                    ->assertSessionHas('error');
            }
            $this->assertFalse((bool) $target->fresh()->admin_locked);
        }

        $this->assertEquals(0, DeviceCommand::count());
    }

    public function test_live_endpoint_show_view_and_command_history_labels(): void
    {
        $this->actingAs($this->admin)
            ->post(route('admin.devices.commands.store', $this->onlineDevice), ['type' => 'lock'])
            ->assertRedirect();

        $liveRes = $this->actingAs($this->admin)
            ->getJson(route('admin.devices.live', $this->onlineDevice));

        $liveRes->assertOk()
            ->assertJson([
                'admin_locked' => true,
                'admin_locked_by_name' => 'Security Admin',
                'latest_command' => [
                    'type' => 'lock',
                    'type_label' => 'Lock Device',
                    'status' => 'pending',
                ],
            ]);

        $showRes = $this->actingAs($this->admin)
            ->get(route('admin.devices.show', $this->onlineDevice));

        $showRes->assertOk()
            ->assertSee('Locked by Security Admin on')
            ->assertSee('Device will restart in 30 seconds. Unsaved work may be lost.')
            ->assertSee('Unlock')
            ->assertSee('Restart');

        // Create unlock and restart commands and verify command-history labels
        DeviceCommand::factory()->create([
            'device_id' => $this->onlineDevice->id,
            'type' => 'unlock',
            'status' => 'success',
            'issued_by' => $this->admin->id,
        ]);
        DeviceCommand::factory()->create([
            'device_id' => $this->onlineDevice->id,
            'type' => 'restart',
            'status' => 'success',
            'issued_by' => $this->admin->id,
        ]);

        $historyRes = $this->actingAs($this->admin)
            ->get(route('admin.reports.command-history'));

        $historyRes->assertOk()
            ->assertSee('Lock Device')
            ->assertSee('Unlock Device')
            ->assertSee('Restart Device');
    }

    public function test_admin_lock_badge_uses_app_timezone_consistently_and_formats_wording(): void
    {
        $originalConfigTz = config('app.timezone');
        $originalPhpTz = date_default_timezone_get();

        try {
            config(['app.timezone' => 'Asia/Kolkata']);
            date_default_timezone_set('Asia/Kolkata');

            $lockedAtIst = Carbon::create(2026, 12, 4, 15, 28, 0, 'Asia/Kolkata');
            $this->onlineDevice->update([
                'admin_locked' => true,
                'admin_locked_at' => $lockedAtIst,
                'admin_locked_by' => $this->admin->id,
                'last_seen_at' => $lockedAtIst,
            ]);

            // 1. /live JSON formats admin_locked_at in config('app.timezone')
            $liveRes = $this->actingAs($this->admin)
                ->getJson(route('admin.devices.live', $this->onlineDevice));

            $liveRes->assertOk()
                ->assertJson([
                    'admin_locked' => true,
                    'admin_locked_by_name' => 'Security Admin',
                    'admin_locked_at_formatted' => 'Dec 04, 2026 15:28',
                    'last_seen_formatted' => 'Dec 04, 2026 15:28:00',
                ]);

            // 2. Show page SSR renders exact wording "Locked by Security Admin on Dec 04, 2026 15:28"
            $showRes = $this->actingAs($this->admin)
                ->get(route('admin.devices.show', $this->onlineDevice));

            $showRes->assertOk()
                ->assertSee('Locked by Security Admin on Dec 04, 2026 15:28');
        } finally {
            config(['app.timezone' => $originalConfigTz]);
            date_default_timezone_set($originalPhpTz);
        }
    }

    public function test_connectivity_offline_activity_and_dashboard_locked_counts(): void
    {
        // Online + admin_locked shows Online + Locked tag and Last/Current Activity
        $this->onlineDevice->update([
            'admin_locked' => true,
            'admin_locked_at' => now(),
            'admin_locked_by' => $this->admin->id,
        ]);

        DeviceActivity::factory()->create([
            'device_id' => $this->onlineDevice->id,
            'type' => 'app_focus',
            'app_name' => 'Google Chrome',
            'started_at' => now()->subMinute(),
        ]);

        $onlineShow = $this->actingAs($this->admin)
            ->get(route('admin.devices.show', $this->onlineDevice));
        $onlineShow->assertOk()
            ->assertSee('Online')
            ->assertSee('Locked')
            ->assertSee('Current Activity');

        // Also create an offline device that only has locked_state = true (not admin_locked)
        $offlineLockedDevice = Device::factory()->enrolled()->create([
            'last_seen_at' => now()->subMinutes(15),
            'locked_state' => true,
            'admin_locked' => false,
        ]);

        DeviceActivity::factory()->create([
            'device_id' => $offlineLockedDevice->id,
            'type' => 'app_focus',
            'app_name' => 'Visual Studio Code',
            'started_at' => now()->subMinutes(20),
        ]);

        $offlineShow = $this->actingAs($this->admin)
            ->get(route('admin.devices.show', $offlineLockedDevice));
        $offlineShow->assertOk()
            ->assertSee('Last Activity')
            ->assertSee('Last seen')
            ->assertDontSee('>Active<', false);

        // Dashboard stats include both locked_devices (admin_locked OR locked_state) and admin_locked_devices
        $dashRes = $this->actingAs($this->admin)
            ->get(route('admin.dashboard'));
        $dashRes->assertOk()
            ->assertSee('Locked Devices')
            ->assertSee('admin-locked');

        $stats = $dashRes->viewData('stats');
        $this->assertEquals(2, $stats['locked_devices']);
        $this->assertEquals(1, $stats['admin_locked_devices']);
    }
}
