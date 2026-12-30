<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use App\Support\DashboardTime;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardTimeTest extends TestCase
{
    use RefreshDatabase;

    public function test_display_converts_once_and_handles_the_local_date_rollover(): void
    {
        config(['app.dashboard_timezone' => 'Asia/Kolkata']);
        $utc = '2026-12-30T04:38:35+00:00';
        $expected = '30 Dec 2026, 10:08:35 AM IST';
        $this->assertSame($expected, DashboardTime::format('2026-12-30 04:38:35'));
        $this->assertSame($expected, DashboardTime::format($utc));
        $this->assertSame($expected, DashboardTime::format('2026-12-30T10:08:35+05:30'));
        $instant = CarbonImmutable::parse($utc);
        $this->assertSame($expected, DashboardTime::format($instant));
        $this->assertSame($utc, $instant->toIso8601String());
        $this->assertSame('31 Dec 2026, 12:00:00 AM IST', DashboardTime::format('2026-12-30 18:30:00'));
        $this->assertSame('UTC', config('app.timezone'));
    }

    public function test_audit_report_filters_on_local_midnight_and_preserves_chronological_order(): void
    {
        config(['app.dashboard_timezone' => 'Asia/Kolkata']);
        $admin = User::factory()->create(['role' => 'super_admin']);
        foreach ([
            ['test_outside_start', '2026-12-30 18:29:59'],
            ['test_inside_start', '2026-12-30 18:30:00'],
            ['test_inside_end', '2026-12-31 18:29:59'],
            ['test_outside_end', '2026-12-31 18:30:00'],
        ] as [$action, $timestamp]) {
            AuditLog::forceCreate(['action' => $action, 'user_id' => $admin->id, 'created_at' => $timestamp]);
        }

        $this->actingAs($admin)->get('/admin/audit-logs?start_date=2026-12-31&end_date=2026-12-31')
            ->assertOk()->assertSeeInOrder(['Test Inside End', 'Test Inside Start'])
            ->assertDontSee('Test Outside Start')->assertDontSee('Test Outside End');
    }
}
