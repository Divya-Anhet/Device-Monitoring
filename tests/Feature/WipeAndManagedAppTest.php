<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Device;
use App\Models\DeviceCommand;
use App\Models\ManagedApp;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class WipeAndManagedAppTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $employeeUser;
    private Device $windowsDevice;
    private string $plainToken;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create([
            'name' => 'Super Admin',
            'role' => 'super_admin',
            'password' => Hash::make('AdminPass123!'),
        ]);

        $this->employeeUser = User::factory()->create([
            'name' => 'Regular User',
            'role' => 'employee',
            'password' => Hash::make('UserPass123!'),
        ]);

        $this->plainToken = 'dvt_wipe_test_token_123456';
        $this->windowsDevice = Device::factory()->enrolled()->create([
            'name' => 'WORKSTATION-42',
            'platform' => 'windows',
            'api_token_hash' => hash('sha256', $this->plainToken),
            'last_seen_at' => now(),
        ]);
    }

    public function test_wipe_device_is_hidden_and_blocked_when_temporarily_disabled(): void
    {
        $this->assertFalse(config('monitoring.wipe.enabled'));

        $androidToken = 'dvt_android_wipe_block_token';
        $androidDevice = Device::factory()->enrolled()->create([
            'name' => 'ANDROID-TAB-01',
            'platform' => 'android',
            'api_token_hash' => hash('sha256', $androidToken),
            'last_seen_at' => now(),
        ]);

        // 1. Wipe Device button and modal are hidden from the admin UI (Android & Windows)
        foreach ([$androidDevice, $this->windowsDevice] as $targetDevice) {
            $this->actingAs($this->admin)
                ->get(route('admin.devices.show', $targetDevice))
                ->assertOk()
                ->assertDontSee('Wipe Device')
                ->assertDontSee('Confirm Remote Device Wipe');
        }

        // 2. Direct web POST is blocked and creates no command or audit log
        $this->actingAs($this->admin)
            ->post(route('admin.devices.commands.store', $androidDevice), [
                'type' => 'wipe',
                'confirm_device_name' => $androidDevice->name,
                'password' => 'AdminPass123!',
            ])
            ->assertRedirect()
            ->assertSessionHas('error', 'Wipe Device is temporarily disabled.');

        // 3. Direct JSON/API request cannot bypass the UI restriction
        $this->actingAs($this->admin)
            ->postJson(route('admin.devices.commands.store', $androidDevice), [
                'type' => 'wipe',
                'confirm_device_name' => $androidDevice->name,
                'password' => 'AdminPass123!',
            ])
            ->assertStatus(503)
            ->assertJson(['message' => 'Wipe Device is temporarily disabled.']);

        $this->assertEquals(0, DeviceCommand::where('type', 'wipe')->count());
        $this->assertEquals(0, AuditLog::where('action', 'device.wipe')->count());

        // 4. Even if a pending wipe command existed, heartbeat will not deliver it
        DeviceCommand::create([
            'device_id' => $androidDevice->id,
            'type' => 'wipe',
            'status' => 'pending',
            'issued_by' => $this->admin->id,
            'expires_at' => now()->addHour(),
        ]);

        $this->withToken($androidToken)
            ->postJson(route('api.v1.devices.heartbeat'))
            ->assertOk()
            ->assertJson(['pending_commands' => []]);

        // 5. Other device actions (lock) continue working normally
        $this->actingAs($this->admin)
            ->post(route('admin.devices.commands.store', $this->windowsDevice), [
                'type' => 'lock',
            ])
            ->assertRedirect()
            ->assertSessionHas('status');

        $this->assertDatabaseHas('device_commands', [
            'device_id' => $this->windowsDevice->id,
            'type' => 'lock',
            'status' => 'pending',
        ]);
    }

    public function test_wipe_requires_super_admin_device_name_and_password_and_logs_audit(): void
    {
        config(['monitoring.wipe.enabled' => true]);

        // Non-admin cannot issue wipe
        $this->actingAs($this->employeeUser)
            ->post(route('admin.devices.commands.store', $this->windowsDevice), [
                'type' => 'wipe',
                'confirm_device_name' => 'WORKSTATION-42',
                'password' => 'UserPass123!',
            ])
            ->assertForbidden();

        // Wrong password rejected
        $this->actingAs($this->admin)
            ->post(route('admin.devices.commands.store', $this->windowsDevice), [
                'type' => 'wipe',
                'confirm_device_name' => 'WORKSTATION-42',
                'password' => 'WrongPassword!',
            ])
            ->assertSessionHasErrors('password');

        // Wrong device name rejected
        $this->actingAs($this->admin)
            ->post(route('admin.devices.commands.store', $this->windowsDevice), [
                'type' => 'wipe',
                'confirm_device_name' => 'WRONG-NAME',
                'password' => 'AdminPass123!',
            ])
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertEquals(0, DeviceCommand::where('type', 'wipe')->count());

        // Valid wipe succeeds, sets expires_at TTL, and creates audit log
        $this->actingAs($this->admin)
            ->post(route('admin.devices.commands.store', $this->windowsDevice), [
                'type' => 'wipe',
                'confirm_device_name' => 'WORKSTATION-42',
                'password' => 'AdminPass123!',
            ])
            ->assertRedirect()
            ->assertSessionHas('status');

        $cmd = DeviceCommand::where('type', 'wipe')->first();
        $this->assertNotNull($cmd);
        $this->assertNotNull($cmd->expires_at);
        $this->assertSame('pending', $cmd->status);

        $audit = AuditLog::where('action', 'device.wipe')->first();
        $this->assertNotNull($audit);
        $this->assertSame($this->windowsDevice->device_uid, $audit->meta['device_uid'] ?? null);
    }

    public function test_expired_wipe_command_is_not_delivered_on_heartbeat(): void
    {
        $expired = DeviceCommand::create([
            'device_id' => $this->windowsDevice->id,
            'type' => 'wipe',
            'payload' => ['expires_at' => now()->subMinutes(5)->toIso8601String()],
            'status' => 'pending',
            'issued_by' => $this->admin->id,
            'expires_at' => now()->subMinutes(5),
        ]);

        $res = $this->withToken($this->plainToken)
            ->postJson(route('api.v1.devices.heartbeat'));

        $res->assertOk()
            ->assertJson(['pending_commands' => []]);

        $expired->refresh();
        $this->assertSame('failed', $expired->status);
        $this->assertSame('expired', $expired->result_message);
    }

    public function test_managed_app_catalog_validation_and_deployment_audit(): void
    {
        $validSha = str_repeat('a', 64);

        // Non-admin blocked
        $this->actingAs($this->employeeUser)
            ->get(route('admin.apps.index'))
            ->assertForbidden();

        // Agent package cannot be added to catalog
        $this->actingAs($this->admin)
            ->post(route('admin.apps.store'), [
                'name' => 'Agent Self',
                'platform' => 'android',
                'package_id' => 'com.company.deviceagent',
                'version' => '1.0.0',
                'download_url' => 'https://example.com/agent.apk',
                'sha256' => $validSha,
            ])
            ->assertSessionHasErrors('package_id');

        // Non-HTTPS URL rejected
        $this->actingAs($this->admin)
            ->post(route('admin.apps.store'), [
                'name' => '7-Zip',
                'platform' => 'windows',
                'package_id' => '7zip.7zip',
                'version' => '24.08',
                'download_url' => 'http://example.com/7z.msi',
                'sha256' => $validSha,
            ])
            ->assertSessionHasErrors('download_url');

        // Valid app created + audited
        $this->actingAs($this->admin)
            ->post(route('admin.apps.store'), [
                'name' => '7-Zip',
                'platform' => 'windows',
                'package_id' => '7zip.7zip',
                'version' => '24.08',
                'download_url' => 'https://example.com/7z.msi',
                'sha256' => $validSha,
                'silent_args' => '/qn /norestart',
            ])
            ->assertRedirect(route('admin.apps.index'));

        $app = ManagedApp::where('package_id', '7zip.7zip')->first();
        $this->assertNotNull($app);
        $this->assertNotNull(AuditLog::where('action', 'managed_app.created')->first());

        // Deploy & uninstall commands create audit logs
        $this->actingAs($this->admin)
            ->post(route('admin.devices.commands.store', $this->windowsDevice), [
                'type' => 'install_app',
                'managed_app_id' => $app->id,
            ])
            ->assertRedirect()
            ->assertSessionHas('status');

        $this->assertNotNull(AuditLog::where('action', 'device.install_app')->first());

        // Delete app from catalog
        $this->actingAs($this->admin)
            ->delete(route('admin.apps.destroy', $app))
            ->assertRedirect(route('admin.apps.index'));

        $this->assertNotNull(AuditLog::where('action', 'managed_app.deleted')->first());
    }
}
