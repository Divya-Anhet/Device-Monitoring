<?php

namespace Database\Factories;

use App\Models\Device;
use App\Models\DeviceActivity;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<DeviceActivity>
 */
class DeviceActivityFactory extends Factory
{
    protected $model = DeviceActivity::class;

    public function definition(): array
    {
        $startedAt = fake()->dateTimeBetween('-7 days', 'now');
        $duration = fake()->numberBetween(10, 3600);
        $endedAt = (clone $startedAt)->modify("+{$duration} seconds");

        return [
            'device_id' => Device::factory(),
            'client_event_id' => (string) Str::uuid(),
            'type' => fake()->randomElement(['login', 'logout', 'lock', 'unlock', 'app_focus', 'idle_start', 'idle_end']),
            'windows_username' => fake()->userName(),
            'app_name' => fake()->randomElement(['Google Chrome', 'Visual Studio Code', 'Microsoft Teams', 'Slack']),
            'process_name' => fake()->randomElement(['chrome.exe', 'code.exe', 'teams.exe', 'slack.exe']),
            'window_title' => fake()->sentence(3),
            'started_at' => $startedAt,
            'ended_at' => $endedAt,
            'duration_seconds' => $duration,
        ];
    }
}
