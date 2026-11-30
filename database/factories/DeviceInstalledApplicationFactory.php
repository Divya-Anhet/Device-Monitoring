<?php

namespace Database\Factories;

use App\Models\Device;
use App\Models\DeviceInstalledApplication;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DeviceInstalledApplication>
 */
class DeviceInstalledApplicationFactory extends Factory
{
    protected $model = DeviceInstalledApplication::class;

    public function definition(): array
    {
        return [
            'device_id' => Device::factory(),
            'name' => fake()->randomElement([
                'Enterprise Productivity Suite',
                'Corporate Collaboration Tool',
                'Developer Code Editor',
                'Terminal Emulator Pro',
                'Cloud Storage Client',
                'Security Endpoint Agent',
                'Virtual Meeting Client',
                'Database Admin GUI',
            ]),
            'version' => fake()->randomElement(['122.0.6261.95', '24.1.20', '4.35.126', '1.87.2', '2.44.0']),
            'publisher' => fake()->company(),
            'installed_at' => fake()->dateTimeBetween('-1 year', 'now')->format('Y-m-d'),
            'size' => fake()->randomElement(['85 MB', '142 MB', '310 MB', '1.2 GB', '48 MB']),
        ];
    }
}
