<?php

namespace Database\Factories;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AuditLog>
 */
class AuditLogFactory extends Factory
{
    protected $model = AuditLog::class;

    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'action' => fake()->randomElement(['admin_login', 'employee_created', 'device_provisioned', 'command_issued']),
            'target_type' => null,
            'target_id' => null,
            'ip_address' => fake()->ipv4(),
            'meta' => ['info' => 'test metadata'],
            'created_at' => now(),
        ];
    }
}
