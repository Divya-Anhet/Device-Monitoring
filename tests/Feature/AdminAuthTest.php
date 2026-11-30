<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminAuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_screen_can_be_rendered(): void
    {
        $response = $this->get('/admin/login');

        $response->assertStatus(200);
        $response->assertSee('Super Admin Portal');
        $response->assertSee('Sign In to Admin Portal');
    }

    public function test_super_admin_can_authenticate_with_valid_credentials(): void
    {
        $user = User::factory()->create([
            'email' => 'admin@example.com',
            'password' => Hash::make('ValidPassword123!'),
            'role' => 'super_admin',
        ]);

        $response = $this->post('/admin/login', [
            'email' => 'admin@example.com',
            'password' => 'ValidPassword123!',
        ]);

        $this->assertAuthenticatedAs($user);
        $response->assertRedirect('/admin/dashboard');
    }

    public function test_super_admin_cannot_authenticate_with_invalid_password(): void
    {
        $user = User::factory()->create([
            'email' => 'admin@example.com',
            'password' => Hash::make('ValidPassword123!'),
            'role' => 'super_admin',
        ]);

        $response = $this->post('/admin/login', [
            'email' => 'admin@example.com',
            'password' => 'WrongPassword',
        ]);

        $this->assertGuest();
        $response->assertSessionHasErrors('email');
    }

    public function test_unauthenticated_user_cannot_access_dashboard_and_is_redirected_to_login(): void
    {
        $response = $this->get('/admin/dashboard');

        $response->assertRedirect('/admin/login');
    }

    public function test_unauthenticated_user_cannot_access_admin_root_and_is_redirected_to_login(): void
    {
        $response = $this->get('/admin');

        $response->assertRedirect('/admin/login');
    }

    public function test_authenticated_super_admin_can_access_dashboard_with_kpi_cards_and_empty_state(): void
    {
        $user = User::factory()->create([
            'name' => 'Jane Super Admin',
            'email' => 'jane@example.com',
            'role' => 'super_admin',
        ]);

        $response = $this->actingAs($user)->get('/admin/dashboard');

        $response->assertStatus(200);
        $response->assertSee('Welcome back, Jane Super Admin');
        $response->assertSee('Total Registered Devices');
        $response->assertSee('Online Devices');
        $response->assertSee('Offline Devices');
        $response->assertSee('Total Employees');
        $response->assertSee('Recent Device Activity');
        $response->assertSee('No recent device activity');
    }

    public function test_authenticated_super_admin_visiting_login_page_is_redirected_to_dashboard(): void
    {
        $user = User::factory()->create([
            'role' => 'super_admin',
        ]);

        $response = $this->actingAs($user)->get('/admin/login');

        $response->assertRedirect('/admin/dashboard');
    }

    public function test_super_admin_can_logout_and_session_is_invalidated(): void
    {
        $user = User::factory()->create([
            'role' => 'super_admin',
        ]);

        $response = $this->actingAs($user)->post('/admin/logout');

        $this->assertGuest();
        $response->assertRedirect('/admin/login');
    }

    public function test_non_super_admin_user_cannot_access_dashboard(): void
    {
        $user = User::factory()->create([
            'role' => 'employee',
        ]);

        $response = $this->actingAs($user)->get('/admin/dashboard');

        $response->assertForbidden();
    }

    public function test_make_super_admin_command_creates_account_securely(): void
    {
        $this->artisan('make:super-admin', [
            '--name' => 'Admin Boss',
            '--email' => 'boss@example.com',
            '--password' => 'SecurePass123!',
        ])
            ->expectsOutputToContain('Super Admin account [boss@example.com] created successfully.')
            ->doesntExpectOutputToContain('SecurePass123!')
            ->assertExitCode(0);

        $this->assertDatabaseHas('users', [
            'name' => 'Admin Boss',
            'email' => 'boss@example.com',
            'role' => 'super_admin',
        ]);

        $user = User::where('email', 'boss@example.com')->first();
        $this->assertTrue(Hash::check('SecurePass123!', $user->password));
    }

    public function test_login_attempts_are_throttled_after_too_many_failures(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->post('/admin/login', [
                'email' => 'throttled@example.com',
                'password' => 'wrong-password',
            ]);
        }

        $response = $this->post('/admin/login', [
            'email' => 'throttled@example.com',
            'password' => 'wrong-password',
        ]);

        $response->assertSessionHasErrors('email');
        $errors = session('errors')->get('email');
        $this->assertStringContainsString('Too many login attempts', $errors[0]);
    }
}
