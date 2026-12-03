<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Root URL redirects guests to admin login and authenticated users to admin dashboard.
     */
    public function test_root_redirects_based_on_authentication(): void
    {
        $this->get('/')
            ->assertRedirect(route('admin.login'));

        $admin = User::factory()->create(['role' => 'super_admin']);

        $this->actingAs($admin)
            ->get('/')
            ->assertRedirect(route('admin.dashboard'));
    }
}
