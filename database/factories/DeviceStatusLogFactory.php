<?php

namespace Database\Factories;

use App\Models\Device;
use App\Models\DeviceStatusLog;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DeviceStatusLog>
 */
class DeviceStatusLogFactory extends Factory
{
    protected $model = DeviceStatusLog::class;

    public function definition(): array
    {
        return [
            'device_id' => Device::factory(),
            'status' => fake()->randomElement(['online', 'offline']),
            'changed_at' => now(),
        ];
    }
}
