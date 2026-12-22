<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Device;
use App\Models\DeviceActivity;
use App\Models\DeviceCommand;
use App\Models\DeviceStatusLog;
use App\Models\Employee;
use App\Models\SecurityAlert;
use App\Models\User;
use App\Services\TotpService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class ReportingAndHardeningTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $nonAdmin;
    private Device $device;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create([
            'role' => 'super_admin',
            'password' => Hash::make('AdminPass123!'),
        ]);
        $this->nonAdmin = User::factory()->create([
            'role' => 'employee',
            'password' => Hash::make('UserPass123!'),
        ]);

        $employee = Employee::factory()->create(['name' => 'Alice Tester']);
        $this->device = Device::factory()->enrolled()->create([
            'name' => 'LAPTOP-ALICE',
            'platform' => 'windows',
            'employee_id' => $employee->id,
            'last_seen_at' => now(),
            'admin_locked' => false,
            'locked_state' => false,
        ]);

        DeviceActivity::create([
            'device_id' => $this->device->id,
            'client_event_id' => '11111111-1111-4111-8111-111111111111',
            'type' => 'app_focus',
            'windows_username' => 'alice',
            'app_name' => 'Code',
            'process_name' => 'Code.exe',
            'window_title' => 'main.php',
            'started_at' => now()->subMinutes(10),
            'ended_at' => now()->subMinutes(5),
            'duration_seconds' => 300,
        ]);

        DeviceActivity::create([
            'device_id' => $this->device->id,
            'client_event_id' => '22222222-2222-4222-8222-222222222222',
            'type' => 'login',
            'windows_username' => 'alice',
            'started_at' => now()->subHour(),
        ]);

        DeviceStatusLog::create([
            'device_id' => $this->device->id,
            'status' => 'online',
            'changed_at' => now()->subMinutes(30),
        ]);

        DeviceCommand::create([
            'device_id' => $this->device->id,
            'type' => 'lock',
            'status' => 'success',
            'issued_by' => $this->admin->id,
        ]);

        SecurityAlert::create([
            'device_id' => $this->device->id,
            'alert_type' => 'policy_drift',
            'severity' => 'high',
            'message' => 'Test alert',
            'detected_at' => now(),
        ]);

        AuditLog::create([
            'actor_id' => $this->admin->id,
            'action' => 'device.lock',
            'meta' => ['device_uid' => $this->device->device_uid],
            'created_at' => now(),
        ]);
    }

    public function test_dashboard_widgets_present(): void
    {
        $this->actingAs($this->admin)
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('unlocked')
            ->assertSee('Tamper & Security Alerts');
    }

    public function test_all_reports_render_filter_by_date_and_export_csv(): void
    {
        $from = now()->subDay()->toDateString();
        $to = now()->addDay()->toDateString();

        $reportRoutes = [
            'admin.reports.device-activity',
            'admin.reports.employee-activity',
            'admin.reports.app-usage',
            'admin.reports.screen-time',
            'admin.reports.login-logout',
            'admin.reports.online-offline',
            'admin.reports.command-history',
            'admin.reports.tamper-alerts',
            'admin.audit-logs.index',
        ];

        foreach ($reportRoutes as $name) {
            $this->actingAs($this->admin)
                ->get(route($name, ['from' => $from, 'to' => $to]))
                ->assertOk();

            $csvRes = $this->actingAs($this->admin)
                ->get(route($name, ['from' => $from, 'to' => $to, 'export' => 'csv']));

            $csvRes->assertOk();
            $this->assertStringContainsString('text/csv', (string) $csvRes->headers->get('Content-Type'));
        }
    }

    public function test_authorization_on_every_protected_admin_route(): void
    {
        $routes = collect(Route::getRoutes()->getRoutes())->filter(function ($route) {
            $name = $route->getName() ?? '';
            return str_starts_with($name, 'admin.')
                && ! in_array($name, ['admin.login', 'admin.login.submit', 'admin.two-factor.show', 'admin.two-factor.verify'], true);
        });

        $this->assertGreaterThan(20, $routes->count());

        foreach ($routes as $route) {
            $middleware = $route->gatherMiddleware();
            $this->assertContains('auth', $middleware, "Route {$route->getName()} must require auth middleware");
            $this->assertContains('admin', $middleware, "Route {$route->getName()} must require admin middleware");

            $method = $route->methods()[0];
            $uri = '/' . ltrim($route->uri(), '/');
            $uri = preg_replace('/\{[^}]+\}/', '1', $uri);

            // Guest must be blocked (302 to login, or 401/403/404 if model binding runs first)
            $guestRes = $this->call($method, $uri);
            $this->assertTrue(
                in_array($guestRes->getStatusCode(), [302, 401, 403, 404], true),
                "Guest should be blocked on {$method} {$uri} (got {$guestRes->getStatusCode()})"
            );

            // Non-super-admin must get 403 (or 404 if model binding runs first)
            $nonAdminRes = $this->actingAs($this->nonAdmin)->call($method, $uri);
            $this->assertTrue(
                in_array($nonAdminRes->getStatusCode(), [403, 404], true),
                "Non-admin should be blocked on {$method} {$uri} (got {$nonAdminRes->getStatusCode()})"
            );
        }
    }

    public function test_super_admin_optional_two_factor_and_security_headers(): void
    {
        $secret = TotpService::generateSecret();
        $this->admin->update([
            'two_factor_enabled' => true,
            'two_factor_secret' => $secret,
        ]);

        // Password login redirects to 2FA challenge
        $this->post(route('admin.login.submit'), [
            'email' => $this->admin->email,
            'password' => 'AdminPass123!',
        ])->assertRedirect(route('admin.two-factor.show'));

        $this->assertGuest();

        // Invalid 2FA code rejected
        $this->post(route('admin.two-factor.verify'), ['code' => '000000'])
            ->assertSessionHasErrors('code');

        // Valid TOTP code completes login
        $validCode = TotpService::generateCode($secret);
        $this->post(route('admin.two-factor.verify'), ['code' => $validCode])
            ->assertRedirect(route('admin.dashboard'));

        $this->assertAuthenticatedAs($this->admin);

        // Security headers present
        $res = $this->actingAs($this->admin)->get(route('admin.dashboard'));
        $res->assertHeader('X-Content-Type-Options', 'nosniff');
        $res->assertHeader('X-Frame-Options', 'SAMEORIGIN');
    }
}
