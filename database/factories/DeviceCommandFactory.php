<?php

namespace Database\Factories;

use App\Models\Device;
use App\Models\DeviceCommand;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DeviceCommand>
 */
class DeviceCommandFactory extends Factory
{
    protected $model = DeviceCommand::class;

    public function definition(): array
    {
        return [
            'device_id' => Device::factory(),
            'type' => 'lock',
            'status' => 'pending',
            'issued_by' => User::factory(),
            'result_message' => null,
            'sent_at' => null,
            'completed_at' => null,
        ];
    }

    public function sent(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => 'sent',
            'sent_at' => now(),
        ]);
    }

    public function success(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => 'success',
            'sent_at' => now()->subSeconds(30),
            'completed_at' => now(),
            'result_message' => 'Command executed successfully.',
        ]);
    }

    public function failed(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => 'failed',
            'sent_at' => now()->subSeconds(30),
            'completed_at' => now(),
            'result_message' => 'Command execution failed.',
        ]);
    }
}
