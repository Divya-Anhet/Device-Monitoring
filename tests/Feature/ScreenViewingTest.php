<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Device;
use App\Models\Employee;
use App\Models\ScreenSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ScreenViewingTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $nonAdmin;
    private Employee $employee;
    private Device $onlineDevice;
    private string $plainToken;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

        $this->admin = User::factory()->create([
            'name' => 'Viewer Admin',
            'role' => 'super_admin',
        ]);

        $this->nonAdmin = User::factory()->create([
            'name' => 'Normal User',
            'role' => 'employee',
        ]);

        $this->employee = Employee::factory()->create([
            'name' => 'Alice Employee',
        ]);

        $this->plainToken = 'dvt_screen_test_token_123456';
        $this->onlineDevice = Device::factory()->enrolled()->create([
            'employee_id' => $this->employee->id,
            'platform' => 'windows',
            'name' => 'Alice-ThinkPad',
            'api_token_hash' => hash('sha256', $this->plainToken),
            'last_seen_at' => now(),
            'admin_locked' => false,
        ]);
    }

    private function sampleJpeg(string $tag = 'FRAME1'): string
    {
        return "\xFF\xD8\xFF\xE0" . $tag . str_repeat("\x00", 32) . "\xFF\xD9";
    }

    private function postRawFrame(string $token, ScreenSession $session, string $bytes, string $contentType = 'image/jpeg')
    {
        return $this->call(
            'POST',
            route('api.v1.devices.screen-sessions.frame', $session),
            [],
            [],
            [],
            [
                'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
                'HTTP_ACCEPT' => 'application/json',
                'CONTENT_TYPE' => $contentType,
            ],
            $bytes
        );
    }

    public function test_authorization_for_admin_screen_session_and_report_routes(): void
    {
        $session = ScreenSession::create([
            'device_id' => $this->onlineDevice->id,
            'requested_by' => $this->admin->id,
            'status' => 'requested',
            'requested_at' => now(),
        ]);

        // Guest redirected
        $this->post(route('admin.devices.screen-sessions.store', $this->onlineDevice))->assertRedirect('/admin/login');
        $this->get(route('admin.screen-sessions.show', $session))->assertRedirect('/admin/login');
        $this->get(route('admin.screen-sessions.status', $session))->assertRedirect('/admin/login');
        $this->get(route('admin.screen-sessions.frame', $session))->assertRedirect('/admin/login');
        $this->post(route('admin.screen-sessions.stop', $session))->assertRedirect('/admin/login');
        $this->get(route('admin.reports.screen-sessions'))->assertRedirect('/admin/login');

        // Non-admin forbidden
        $this->actingAs($this->nonAdmin)->post(route('admin.devices.screen-sessions.store', $this->onlineDevice))->assertForbidden();
        $this->actingAs($this->nonAdmin)->get(route('admin.screen-sessions.show', $session))->assertForbidden();
        $this->actingAs($this->nonAdmin)->get(route('admin.screen-sessions.status', $session))->assertForbidden();
        $this->actingAs($this->nonAdmin)->get(route('admin.screen-sessions.frame', $session))->assertForbidden();
        $this->actingAs($this->nonAdmin)->post(route('admin.screen-sessions.stop', $session))->assertForbidden();
        $this->actingAs($this->nonAdmin)->get(route('admin.reports.screen-sessions'))->assertForbidden();
    }

    public function test_cannot_request_when_offline_admin_locked_non_enrolled_or_duplicate(): void
    {
        $offline = Device::factory()->enrolled()->create(['last_seen_at' => now()->subMinutes(10)]);
        $locked = Device::factory()->enrolled()->create(['last_seen_at' => now(), 'admin_locked' => true]);
        $pending = Device::factory()->create(['status' => 'pending']);
        $revoked = Device::factory()->revoked()->create();

        foreach ([$offline, $locked, $pending, $revoked] as $target) {
            $this->actingAs($this->admin)
                ->post(route('admin.devices.screen-sessions.store', $target))
                ->assertRedirect()
                ->assertSessionHas('error');
        }

        $this->assertEquals(0, ScreenSession::count());

        // Create first open session -> succeeds
        $this->actingAs($this->admin)
            ->post(route('admin.devices.screen-sessions.store', $this->onlineDevice))
            ->assertRedirect();

        // Duplicate request -> rejected
        $this->actingAs($this->admin)
            ->post(route('admin.devices.screen-sessions.store', $this->onlineDevice))
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertEquals(1, ScreenSession::count());
    }

    public function test_full_consent_allow_frame_overwrite_viewer_and_admin_stop_flow(): void
    {
        // 1. Admin requests screen view
        $createRes = $this->actingAs($this->admin)
            ->post(route('admin.devices.screen-sessions.store', $this->onlineDevice));

        $session = ScreenSession::firstOrFail();
        $createRes->assertRedirect(route('admin.screen-sessions.show', $session));

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'screen.request',
            'target_type' => ScreenSession::class,
            'target_id' => $session->id,
        ]);

        // 2. Heartbeat includes requested screen_session
        $hb1 = $this->withToken($this->plainToken)
            ->postJson(route('api.v1.devices.heartbeat'));

        $hb1->assertOk()
            ->assertJson([
                'screen_session' => [
                    'id' => $session->id,
                    'status' => 'requested',
                    'requested_by_name' => 'Viewer Admin',
                ],
            ]);

        $approvalScope = $hb1->json('screen_session.approval_scope');
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $approvalScope);

        // 3. Cannot upload frame before employee ALLOWs
        $this->postRawFrame($this->plainToken, $session, $this->sampleJpeg('BEFORE'))
            ->assertStatus(422)
            ->assertJson(['continue' => false]);

        $this->assertFalse(Storage::disk('local')->exists($session->frameStoragePath()));
        $this->assertEquals(0, $session->fresh()->frame_count);

        // 4. Other device cannot respond or upload frame
        $otherToken = 'dvt_other_device_token_999';
        Device::factory()->enrolled()->create(['api_token_hash' => hash('sha256', $otherToken)]);

        $this->withToken($otherToken)
            ->postJson(route('api.v1.devices.screen-sessions.respond', $session), ['allow' => true])
            ->assertStatus(403);

        // 5. Owning device responds ALLOW
        $this->withToken($this->plainToken)
            ->postJson(route('api.v1.devices.screen-sessions.respond', $session), ['allow' => true, 'consent_mode' => 'standing'])
            ->assertOk()
            ->assertJson(['id' => $session->id, 'status' => 'active']);
        $this->withToken($this->plainToken)
            ->postJson(route('api.v1.devices.screen-sessions.respond', $session), ['allow' => true])
            ->assertOk()->assertJsonPath('status', 'active');
        $this->assertSame(1, AuditLog::where('action', 'screen.allow')->where('target_id', $session->id)->count());

        $this->withToken($this->plainToken)->postJson(route('api.v1.devices.heartbeat'))
            ->assertJsonPath('screen_session.approval_scope', $approvalScope);
        $this->assertSame('standing', AuditLog::where('action', 'screen.allow')->latest('id')->firstOrFail()->meta['consent_mode']);

        $session->refresh();
        $this->assertEquals('active', $session->status);
        $this->assertNotNull($session->responded_at);
        $this->assertNotNull($session->started_at);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'screen.allow',
            'target_id' => $session->id,
        ]);

        // 6. Frame validation: wrong content type, non-JPEG bytes, oversized
        $this->postRawFrame($this->plainToken, $session, $this->sampleJpeg(), 'text/plain')
            ->assertStatus(422);

        $this->postRawFrame($this->plainToken, $session, 'NOT_A_JPEG')
            ->assertStatus(422);

        config(['monitoring.screen_view.frame_max_bytes' => 20]);
        $this->postRawFrame($this->plainToken, $session, $this->sampleJpeg('TOO_LARGE_FOR_20_BYTES'))
            ->assertStatus(422);
        config(['monitoring.screen_view.frame_max_bytes' => 1500000]);

        // Admin /frame returns 404 before any valid frame is stored
        $this->actingAs($this->admin)->get(route('admin.screen-sessions.frame', $session))->assertStatus(404);

        // 7. Valid frames overwrite the single stored file
        $frame1 = $this->sampleJpeg('ONE');
        $frame2 = $this->sampleJpeg('TWO');

        $this->postRawFrame($this->plainToken, $session, $frame1)
            ->assertOk()
            ->assertJson(['continue' => true, 'frame_count' => 1]);

        $this->postRawFrame($this->plainToken, $session, $frame2)
            ->assertOk()
            ->assertJson(['continue' => true, 'frame_count' => 2]);

        $this->assertEquals([$session->frameStoragePath()], Storage::disk('local')->files('screen-frames'));
        $this->assertSame($frame2, Storage::disk('local')->get($session->frameStoragePath()));

        // 8. Admin /frame returns JPEG with Cache-Control: no-store and /status returns live fields
        $adminFrame = $this->actingAs($this->admin)->get(route('admin.screen-sessions.frame', $session));
        $adminFrame->assertOk();
        $this->assertStringContainsString('image/jpeg', (string) $adminFrame->headers->get('Content-Type'));
        $this->assertStringContainsString('no-store', (string) $adminFrame->headers->get('Cache-Control'));
        $this->assertSame($frame2, $adminFrame->getContent());

        $this->actingAs($this->admin)
            ->getJson(route('admin.screen-sessions.status', $session))
            ->assertOk()
            ->assertJson([
                'status' => 'active',
                'frame_count' => 2,
                'has_frame' => true,
            ])
            ->assertJsonStructure(['seconds_remaining', 'last_frame_at']);

        // 9. Admin stops session -> deletes frame file, audits screen.stop, heartbeat becomes null
        $this->actingAs($this->admin)
            ->post(route('admin.screen-sessions.stop', $session))
            ->assertRedirect();

        $session->refresh();
        $this->assertEquals('ended', $session->status);
        $this->assertEquals('admin_stopped', $session->end_reason);
        $this->assertFalse(Storage::disk('local')->exists($session->frameStoragePath()));

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'screen.stop',
            'target_id' => $session->id,
        ]);

        // Subsequent frame upload fails with continue=false
        $this->postRawFrame($this->plainToken, $session, $frame1)
            ->assertStatus(422)
            ->assertJson(['continue' => false]);

        $this->withToken($this->plainToken)
            ->postJson(route('api.v1.devices.heartbeat'))
            ->assertOk()
            ->assertJson(['screen_session' => null]);
    }

    public function test_employee_deny_and_end_and_lock_ends_session(): void
    {
        // 1. Employee denies request
        $s1 = ScreenSession::create([
            'device_id' => $this->onlineDevice->id,
            'requested_by' => $this->admin->id,
            'status' => 'requested',
            'requested_at' => now(),
        ]);

        $this->withToken($this->plainToken)
            ->postJson(route('api.v1.devices.screen-sessions.respond', $s1), ['allow' => false])
            ->assertOk()
            ->assertJson(['status' => 'denied']);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'screen.deny',
            'target_id' => $s1->id,
        ]);

        // /live shows Denied pill
        $this->actingAs($this->admin)
            ->getJson(route('admin.devices.live', $this->onlineDevice))
            ->assertOk()
            ->assertJson([
                'screen_session' => [
                    'status' => 'denied',
                    'status_label' => 'Denied',
                ],
            ]);

        // 2. Employee stops active session via /end
        $s2 = ScreenSession::create([
            'device_id' => $this->onlineDevice->id,
            'requested_by' => $this->admin->id,
            'status' => 'active',
            'requested_at' => now()->subMinute(),
            'started_at' => now()->subSeconds(30),
        ]);
        Storage::disk('local')->put($s2->frameStoragePath(), $this->sampleJpeg());

        $this->withToken($this->plainToken)
            ->postJson(route('api.v1.devices.screen-sessions.end', $s2), ['reason' => 'employee_stopped'])
            ->assertOk()
            ->assertJson(['status' => 'ended', 'end_reason' => 'employee_stopped']);

        $this->assertFalse(Storage::disk('local')->exists($s2->frameStoragePath()));
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'screen.end',
            'target_id' => $s2->id,
        ]);

        // 3. Admin Lock command immediately closes active/requested screen session with lock_active
        $s3 = ScreenSession::create([
            'device_id' => $this->onlineDevice->id,
            'requested_by' => $this->admin->id,
            'status' => 'active',
            'requested_at' => now()->subMinute(),
            'started_at' => now()->subSeconds(20),
        ]);
        Storage::disk('local')->put($s3->frameStoragePath(), $this->sampleJpeg());

        $this->actingAs($this->admin)
            ->post(route('admin.devices.commands.store', $this->onlineDevice), ['type' => 'lock'])
            ->assertRedirect();

        $s3->refresh();
        $this->assertEquals('ended', $s3->status);
        $this->assertEquals('lock_active', $s3->end_reason);
        $this->assertFalse(Storage::disk('local')->exists($s3->frameStoragePath()));
    }

    public function test_scheduler_expires_requests_closes_over_max_duration_and_stale_sessions_and_report_csv(): void
    {
        $timedOutReq = ScreenSession::create([
            'device_id' => $this->onlineDevice->id,
            'requested_by' => $this->admin->id,
            'status' => 'requested',
            'requested_at' => now()->subMinutes(5),
        ]);

        $dev2 = Device::factory()->enrolled()->create();
        $overMax = ScreenSession::create([
            'device_id' => $dev2->id,
            'requested_by' => $this->admin->id,
            'status' => 'active',
            'requested_at' => now()->subMinutes(20),
            'started_at' => now()->subMinutes(18),
            'last_frame_at' => now(),
        ]);
        Storage::disk('local')->put($overMax->frameStoragePath(), $this->sampleJpeg());

        $dev3 = Device::factory()->enrolled()->create([
            'platform' => 'windows',
            'last_seen_at' => now()->subSeconds(75),
        ]);
        $stale = ScreenSession::create([
            'device_id' => $dev3->id,
            'requested_by' => $this->admin->id,
            'status' => 'active',
            'requested_at' => now()->subMinutes(2),
            'started_at' => now()->subMinutes(2),
            'last_frame_at' => now()->subSeconds(75),
        ]);
        Storage::disk('local')->put($stale->frameStoragePath(), $this->sampleJpeg());

        Artisan::call('monitoring:maintain-screen-sessions');

        $this->assertEquals('expired', $timedOutReq->fresh()->status);
        $this->assertEquals('timeout', $timedOutReq->fresh()->end_reason);

        $this->assertEquals('ended', $overMax->fresh()->status);
        $this->assertEquals('max_duration', $overMax->fresh()->end_reason);
        $this->assertFalse(Storage::disk('local')->exists($overMax->frameStoragePath()));

        $this->assertEquals('ended', $stale->fresh()->status);
        $this->assertEquals('device_offline', $stale->fresh()->end_reason);
        $this->assertFalse(Storage::disk('local')->exists($stale->frameStoragePath()));

        // Audit labels map cleanly
        foreach (['screen.request', 'screen.allow', 'screen.deny', 'screen.stop', 'screen.end'] as $code) {
            $this->assertArrayHasKey($code, AuditLog::ACTION_LABELS);
        }

        // Report HTML & CSV export
        $reportHtml = $this->actingAs($this->admin)->get(route('admin.reports.screen-sessions'));
        $reportHtml->assertOk()
            ->assertSee('Authorized Screen Sessions')
            ->assertSee('Alice-ThinkPad')
            ->assertSee('Viewer Admin')
            ->assertSee('Expired');

        $csvRes = $this->actingAs($this->admin)->get(route('admin.reports.screen-sessions', ['export' => 'csv']));
        $csvRes->assertOk();
        $csvContent = $csvRes->streamedContent();
        $this->assertStringContainsString('Device Name', $csvContent);
        $this->assertStringContainsString('Alice-ThinkPad', $csvContent);
        $this->assertStringContainsString('Approval timed out', $csvContent);
    }

    public function test_windows_frame_progress_and_failed_first_frame_are_distinct_from_consent(): void
    {
        $token = 'dvt_windows_screen_frame_fixture';
        $this->onlineDevice->update(['api_token_hash' => hash('sha256', $token)]);
        $session = ScreenSession::create([
            'device_id' => $this->onlineDevice->id,
            'requested_by' => $this->admin->id,
            'status' => 'requested',
            'requires_consent' => true,
            'requested_at' => now(),
        ]);

        $this->postRawFrame($token, $session, $this->sampleJpeg())->assertUnprocessable();
        $this->withToken($token)
            ->postJson(route('api.v1.devices.screen-sessions.respond', $session), ['allow' => true])
            ->assertOk();
        $this->actingAs($this->admin)->getJson(route('admin.screen-sessions.status', $session))
            ->assertJsonPath('stream_state', 'waiting_for_frame')
            ->assertJsonPath('first_frame_at', null);

        $this->postRawFrame($token, $session, $this->sampleJpeg())->assertOk();
        $first = $session->fresh()->first_frame_at;
        $this->assertNotNull($first);
        $this->travel(2)->seconds();
        $this->postRawFrame($token, $session, $this->sampleJpeg())->assertOk();
        $updated = $session->fresh();
        $this->assertTrue($updated->first_frame_at->equalTo($first));
        $this->assertTrue($updated->last_frame_at->greaterThan($first));
        $this->getJson(route('admin.screen-sessions.status', $session))
            ->assertJsonPath('stream_state', 'streaming')
            ->assertJsonPath('frame_count', 2);
        $this->get(route('admin.screen-sessions.frame', $session))->assertOk();
        $this->get(route('admin.screen-sessions.show', $session))->assertOk()->assertSee('First Frame');
        $this->postJson(route('admin.screen-sessions.stop', $session))->assertOk();
        $this->postRawFrame($token, $session, $this->sampleJpeg())->assertUnprocessable();
        $this->get(route('admin.screen-sessions.frame', $session))->assertNotFound();

        $stalled = ScreenSession::create([
            'device_id' => $this->onlineDevice->id,
            'requested_by' => $this->admin->id,
            'status' => 'active',
            'requested_at' => now()->subSeconds(55),
            'started_at' => now()->subSeconds(41),
        ]);
        $this->getJson(route('admin.screen-sessions.status', $stalled))
            ->assertJsonPath('stream_state', 'interrupted')
            ->assertJsonPath('has_frame', false);
        $this->artisan('monitoring:maintain-screen-sessions')->assertSuccessful();
        $this->assertSame('failed', $stalled->fresh()->status);
        $this->assertSame('first_frame_timeout', $stalled->fresh()->end_reason);
    }

    public function test_active_session_stays_alive_with_recent_heartbeat_or_frame_and_ends_past_platform_threshold(): void
    {
        // 1. Active session with no frames for 25s (> legacy 15s) MUST stay active if heartbeat is within 60s
        $this->onlineDevice->update(['last_seen_at' => now()->subSeconds(10)]);
        $aliveByHeartbeat = ScreenSession::create([
            'device_id' => $this->onlineDevice->id,
            'requested_by' => $this->admin->id,
            'status' => 'active',
            'requested_at' => now()->subSeconds(40),
            'started_at' => now()->subSeconds(25),
            'last_frame_at' => null,
        ]);

        // 2. Fresh frame upload updates device.last_seen_at as liveness proof
        $frameToken = 'dvt_frame_liveness_token_123';
        $frameDevice = Device::factory()->enrolled()->create([
            'platform' => 'windows',
            'api_token_hash' => hash('sha256', $frameToken),
            'last_seen_at' => now()->subMinutes(5),
        ]);
        $frameSession = ScreenSession::create([
            'device_id' => $frameDevice->id,
            'requested_by' => $this->admin->id,
            'status' => 'active',
            'requested_at' => now()->subMinutes(3),
            'started_at' => now()->subMinutes(3),
            'last_frame_at' => now()->subMinutes(2),
        ]);

        $this->postRawFrame($frameToken, $frameSession, $this->sampleJpeg())
            ->assertOk()
            ->assertJson(['continue' => true]);

        $this->assertTrue($frameDevice->fresh()->last_seen_at->isAfter(now()->subSeconds(10)));

        // 3. Session with no heartbeat and no frame for > 60s (Windows threshold) MUST end as device_offline
        $offlineDevice = Device::factory()->enrolled()->create([
            'platform' => 'windows',
            'last_seen_at' => now()->subSeconds(75),
        ]);
        $offlineSession = ScreenSession::create([
            'device_id' => $offlineDevice->id,
            'requested_by' => $this->admin->id,
            'status' => 'active',
            'requested_at' => now()->subMinutes(3),
            'started_at' => now()->subMinutes(2),
            'last_frame_at' => now()->subSeconds(75),
        ]);

        Artisan::call('monitoring:maintain-screen-sessions');

        $this->assertEquals('active', $aliveByHeartbeat->fresh()->status);
        $this->assertNull($aliveByHeartbeat->fresh()->end_reason);

        $this->assertEquals('active', $frameSession->fresh()->status);

        $this->assertEquals('ended', $offlineSession->fresh()->status);
        $this->assertEquals('device_offline', $offlineSession->fresh()->end_reason);
    }
}
