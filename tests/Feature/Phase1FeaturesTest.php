<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Device;
use App\Models\DeviceActivity;
use App\Models\DeviceCommand;
use App\Models\DeviceStatusLog;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class Phase1FeaturesTest extends TestCase
{
    use RefreshDatabase;

    protected User $adminUser;
    protected Device $enrolledDevice;
    protected string $plainToken;

    protected function setUp(): void
    {
        parent::setUp();

        $this->adminUser = User::factory()->create([
            'role' => 'super_admin',
        ]);

        $this->plainToken = 'dvt_sample_test_token_phase1_' . bin2hex(random_bytes(16));
        $this->enrolledDevice = Device::factory()->enrolled()->create([
            'platform' => 'windows',
            'api_token_hash' => hash('sha256', $this->plainToken),
            'last_seen_at' => now(),
            'locked_state' => false,
            'current_username' => null,
        ]);
    }

    public function test_activities_happy_path_and_duplicate_protection(): void
    {
        $activitiesPayload = [
            'activities' => [
                [
                    'client_event_id' => 'evt-1001',
                    'type' => 'login',
                    'windows_username' => 'alice.smith',
                    'started_at' => now()->subMinutes(10)->toIso8601String(),
                ],
                [
                    'client_event_id' => 'evt-1002',
                    'type' => 'app_focus',
                    'app_name' => 'Visual Studio Code',
                    'process_name' => 'Code.exe',
                    'window_title' => 'DeviceController.php - Visual Studio Code',
                    'started_at' => now()->subMinutes(8)->toIso8601String(),
                    'ended_at' => now()->subMinutes(5)->toIso8601String(),
                    'duration_seconds' => 180,
                ],
            ],
        ];

        // First submission -> 2 accepted, 0 duplicates
        $response = $this->withToken($this->plainToken)
            ->postJson(route('api.v1.devices.activities'), $activitiesPayload);

        $response->assertOk()
            ->assertJson([
                'accepted' => 2,
                'duplicates' => 0,
            ]);

        $this->assertDatabaseHas('device_activities', [
            'device_id' => $this->enrolledDevice->id,
            'client_event_id' => 'evt-1001',
            'type' => 'login',
            'windows_username' => 'alice.smith',
        ]);

        $this->enrolledDevice->refresh();
        $this->assertEquals('alice.smith', $this->enrolledDevice->current_username);

        // Second submission with one new event and one duplicate
        $secondPayload = [
            'activities' => [
                [
                    'client_event_id' => 'evt-1001', // duplicate
                    'type' => 'login',
                    'started_at' => now()->subMinutes(10)->toIso8601String(),
                ],
                [
                    'client_event_id' => 'evt-1003', // new
                    'type' => 'lock',
                    'started_at' => now()->subMinutes(2)->toIso8601String(),
                ],
            ],
        ];

        $secondResponse = $this->withToken($this->plainToken)
            ->postJson(route('api.v1.devices.activities'), $secondPayload);

        $secondResponse->assertOk()
            ->assertJson([
                'accepted' => 1,
                'duplicates' => 1,
            ]);

        $this->enrolledDevice->refresh();
        $this->assertTrue($this->enrolledDevice->locked_state);
    }

    public function test_logout_closes_open_login_activity(): void
    {
        $loginTime = now()->subMinutes(30);

        // Submit open login
        $this->withToken($this->plainToken)
            ->postJson(route('api.v1.devices.activities'), [
                'activities' => [
                    [
                        'client_event_id' => 'evt-login-1',
                        'type' => 'login',
                        'windows_username' => 'bob.dev',
                        'started_at' => $loginTime->toIso8601String(),
                    ],
                ],
            ])->assertOk();

        $openLogin = DeviceActivity::where('client_event_id', 'evt-login-1')->first();
        $this->assertNull($openLogin->ended_at);
        $this->assertNull($openLogin->duration_seconds);

        // Submit logout
        $logoutTime = now()->subMinutes(5);
        $this->withToken($this->plainToken)
            ->postJson(route('api.v1.devices.activities'), [
                'activities' => [
                    [
                        'client_event_id' => 'evt-logout-1',
                        'type' => 'logout',
                        'started_at' => $logoutTime->toIso8601String(),
                    ],
                ],
            ])->assertOk();

        $openLogin->refresh();
        $this->assertNotNull($openLogin->ended_at);
        $this->assertGreaterThan(0, $openLogin->duration_seconds);

        $this->enrolledDevice->refresh();
        $this->assertNull($this->enrolledDevice->current_username);
    }

    public function test_activities_validation_negative_cases(): void
    {
        // 422 on invalid event type
        $response = $this->withToken($this->plainToken)
            ->postJson(route('api.v1.devices.activities'), [
                'activities' => [
                    [
                        'client_event_id' => 'evt-bad-type',
                        'type' => 'non_existent_type',
                        'started_at' => now()->toIso8601String(),
                    ],
                ],
            ]);
        $response->assertStatus(422)
            ->assertJsonValidationErrors('activities.0.type');

        // 422 on ended_at before started_at
        $badDateResponse = $this->withToken($this->plainToken)
            ->postJson(route('api.v1.devices.activities'), [
                'activities' => [
                    [
                        'client_event_id' => 'evt-bad-date',
                        'type' => 'app_focus',
                        'started_at' => now()->toIso8601String(),
                        'ended_at' => now()->subMinutes(5)->toIso8601String(),
                    ],
                ],
            ]);
        $badDateResponse->assertStatus(422)
            ->assertJsonValidationErrors('activities.0.ended_at');

        // 422 on empty array
        $emptyResponse = $this->withToken($this->plainToken)
            ->postJson(route('api.v1.devices.activities'), [
                'activities' => [],
            ]);
        $emptyResponse->assertStatus(422)
            ->assertJsonValidationErrors('activities');
    }

    public function test_device_auth_failures_and_revoked_token_audit(): void
    {
        // Missing token -> 401
        $this->postJson(route('api.v1.devices.heartbeat'))
            ->assertStatus(401);

        // Unknown token -> 401 and audit entry
        $this->withToken('dvt_non_existent_fake_token')
            ->postJson(route('api.v1.devices.heartbeat'))
            ->assertStatus(401);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'revoked_device_attempt',
        ]);

        // Revoked device token -> 401 and audit entry
        $revokedToken = 'dvt_revoked_test_token_123';
        Device::factory()->revoked()->create([
            'api_token_hash' => hash('sha256', $revokedToken),
        ]);

        $this->withToken($revokedToken)
            ->postJson(route('api.v1.devices.heartbeat'))
            ->assertStatus(401);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'revoked_device_attempt',
        ]);
    }

    public function test_heartbeat_delivers_pending_commands_and_marks_sent_once(): void
    {
        $command = DeviceCommand::factory()->create([
            'device_id' => $this->enrolledDevice->id,
            'type' => 'lock',
            'status' => 'pending',
            'issued_by' => $this->adminUser->id,
        ]);

        // First heartbeat: should return command and mark it 'sent'
        $response = $this->withToken($this->plainToken)
            ->postJson(route('api.v1.devices.heartbeat'), [
                'locked_state' => false,
                'current_username' => 'sarah.connor',
            ]);

        $response->assertOk()
            ->assertJson([
                'status' => 'acknowledged',
                'pending_commands' => [
                    [
                        'id' => $command->id,
                        'type' => 'lock',
                    ],
                ],
            ])
            ->assertJsonStructure(['server_time', 'heartbeat_interval']);

        $command->refresh();
        $this->assertEquals('sent', $command->status);
        $this->assertNotNull($command->sent_at);

        $this->enrolledDevice->refresh();
        $this->assertEquals('sarah.connor', $this->enrolledDevice->current_username);

        // Second heartbeat: pending_commands must be empty (no double delivery)
        $secondResponse = $this->withToken($this->plainToken)
            ->postJson(route('api.v1.devices.heartbeat'));

        $secondResponse->assertOk()
            ->assertJson([
                'pending_commands' => [],
            ]);
    }

    public function test_command_result_flow_and_locked_state(): void
    {
        $command = DeviceCommand::factory()->sent()->create([
            'device_id' => $this->enrolledDevice->id,
            'type' => 'lock',
            'issued_by' => $this->adminUser->id,
        ]);

        $response = $this->withToken($this->plainToken)
            ->postJson(route('api.v1.devices.commands.result', $command), [
                'status' => 'success',
                'message' => 'Windows workstation locked successfully via LockWorkStation API.',
            ]);

        $response->assertOk()
            ->assertJson([
                'command_id' => $command->id,
                'status' => 'success',
            ]);

        $command->refresh();
        $this->assertEquals('success', $command->status);
        $this->assertEquals('Windows workstation locked successfully via LockWorkStation API.', $command->result_message);
        $this->assertNotNull($command->completed_at);

        $this->enrolledDevice->refresh();
        $this->assertTrue($this->enrolledDevice->locked_state);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'command_completed',
        ]);
    }

    public function test_device_cannot_update_another_devices_command(): void
    {
        $otherDevice = Device::factory()->enrolled()->create();
        $otherCommand = DeviceCommand::factory()->sent()->create([
            'device_id' => $otherDevice->id,
            'type' => 'lock',
            'issued_by' => $this->adminUser->id,
        ]);

        // Attempting to update other device's command -> 403
        $this->withToken($this->plainToken)
            ->postJson(route('api.v1.devices.commands.result', $otherCommand), [
                'status' => 'success',
            ])->assertStatus(403);
    }

    public function test_admin_can_issue_lock_command_and_validation_rules(): void
    {
        // Online and enrolled device
        $this->actingAs($this->adminUser)
            ->post(route('admin.devices.commands.store', $this->enrolledDevice), [
                'type' => 'lock',
            ])
            ->assertRedirect()
            ->assertSessionHas('status');

        $this->assertDatabaseHas('device_commands', [
            'device_id' => $this->enrolledDevice->id,
            'type' => 'lock',
            'status' => 'pending',
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'device.lock',
        ]);

        // Reject duplicate pending command
        $this->actingAs($this->adminUser)
            ->post(route('admin.devices.commands.store', $this->enrolledDevice), [
                'type' => 'lock',
            ])
            ->assertRedirect()
            ->assertSessionHas('error');

        // Invalid command type rejected by Form Request
        $this->actingAs($this->adminUser)
            ->post(route('admin.devices.commands.store', $this->enrolledDevice), [
                'type' => 'format_disk',
            ])
            ->assertSessionHasErrors('type');

        // Offline device cannot receive commands
        $offlineDevice = Device::factory()->enrolled()->create([
            'last_seen_at' => now()->subHours(2),
        ]);
        $this->actingAs($this->adminUser)
            ->post(route('admin.devices.commands.store', $offlineDevice), [
                'type' => 'lock',
            ])
            ->assertRedirect()
            ->assertSessionHas('error');

        // Revoked device cannot receive commands
        $revokedDevice = Device::factory()->revoked()->create();
        $this->actingAs($this->adminUser)
            ->post(route('admin.devices.commands.store', $revokedDevice), [
                'type' => 'lock',
            ])
            ->assertRedirect()
            ->assertSessionHas('error');
    }

    public function test_scheduler_times_out_stale_commands(): void
    {
        $staleCommand = DeviceCommand::factory()->create([
            'device_id' => $this->enrolledDevice->id,
            'type' => 'lock',
            'status' => 'sent',
            'created_at' => now()->subMinutes(5),
            'issued_by' => $this->adminUser->id,
        ]);

        $freshCommand = DeviceCommand::factory()->create([
            'device_id' => $this->enrolledDevice->id,
            'type' => 'lock',
            'status' => 'pending',
            'created_at' => now()->subSeconds(10),
            'issued_by' => $this->adminUser->id,
        ]);

        Artisan::call('monitoring:timeout-commands');

        $staleCommand->refresh();
        $this->assertEquals('failed', $staleCommand->status);
        $this->assertEquals('timeout', $staleCommand->result_message);

        $freshCommand->refresh();
        $this->assertEquals('pending', $freshCommand->status);
    }

    public function test_scheduler_detects_offline_devices_and_writes_logs(): void
    {
        // Enrolled device that hasn't pinged in 10 minutes
        $deviceGoneOffline = Device::factory()->enrolled()->create([
            'last_seen_at' => now()->subMinutes(10),
        ]);

        Artisan::call('monitoring:detect-offline-devices');

        $this->assertDatabaseHas('device_status_logs', [
            'device_id' => $deviceGoneOffline->id,
            'status' => 'offline',
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'device_offline',
        ]);
    }

    public function test_admin_reports_and_audit_logs_load_filter_and_export_csv(): void
    {
        $employee = Employee::factory()->create();
        $this->enrolledDevice->update(['employee_id' => $employee->id]);

        DeviceActivity::factory()->create([
            'device_id' => $this->enrolledDevice->id,
            'type' => 'login',
            'windows_username' => 'testuser',
        ]);

        DeviceActivity::factory()->create([
            'device_id' => $this->enrolledDevice->id,
            'type' => 'app_focus',
            'app_name' => 'Firefox',
            'duration_seconds' => 120,
        ]);

        DeviceStatusLog::create([
            'device_id' => $this->enrolledDevice->id,
            'status' => 'online',
            'changed_at' => now(),
        ]);

        DeviceCommand::factory()->create([
            'device_id' => $this->enrolledDevice->id,
            'issued_by' => $this->adminUser->id,
        ]);

        AuditLog::create([
            'user_id' => $this->adminUser->id,
            'action' => 'admin_login',
            'created_at' => now(),
        ]);

        $routes = [
            'admin.reports.login-logout',
            'admin.reports.app-usage',
            'admin.reports.online-offline',
            'admin.reports.command-history',
            'admin.audit-logs.index',
        ];

        foreach ($routes as $route) {
            // View test
            $viewResp = $this->actingAs($this->adminUser)->get(route($route));
            $viewResp->assertOk();

            // Filter test
            $filterResp = $this->actingAs($this->adminUser)->get(route($route, [
                'device_id' => $this->enrolledDevice->id,
            ]));
            $filterResp->assertOk();

            // CSV Export test
            $csvResp = $this->actingAs($this->adminUser)->get(route($route, ['export' => 'csv']));
            $csvResp->assertOk();
            $this->assertStringContainsString('text/csv', $csvResp->headers->get('content-type'));
        }
    }

    public function test_admin_only_access_rules(): void
    {
        $nonAdmin = User::factory()->create(['role' => 'user']);

        // Guest redirect to login
        $this->get(route('admin.reports.login-logout'))
            ->assertRedirect(route('admin.login'));

        // Non-admin 403
        $this->actingAs($nonAdmin)->get(route('admin.reports.login-logout'))
            ->assertStatus(403);
    }
}
