<?php

namespace Database\Factories;

use App\Models\Device;
use App\Models\Employee;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Device>
 */
class DeviceFactory extends Factory
{
    /**
     * The name of the factory's corresponding model.
     *
     * @var string
     */
    protected $model = Device::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $platform = fake()->randomElement(['windows', 'android']);

        return [
            'device_uid' => Device::generateUid(),
            'employee_id' => Employee::factory(),
            'name' => ($platform === 'windows' ? 'ThinkPad X1 - ' : 'Pixel Tablet - ') . fake()->firstName(),
            'platform' => $platform,
            'hardware_uuid' => null,
            'os_name' => $platform === 'windows' ? 'Windows 11 Pro' : 'Android 14',
            'os_version' => $platform === 'windows' ? '23H2 (Build 22631)' : 'API Level 34',
            'serial_number' => strtoupper(Str::random(12)),
            'enrollment_token_hash' => hash('sha256', Str::random(32)),
            'enrollment_token_expires_at' => now()->addHours(48),
            'api_token_hash' => null,
            'status' => 'pending',
            'ip_address' => null,
            'enrolled_at' => null,
            'last_seen_at' => null,
        ];
    }

    /**
     * State for successfully enrolled device.
     */
    public function enrolled(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => 'enrolled',
            'hardware_uuid' => fake()->uuid(),
            'enrollment_token_hash' => null,
            'enrollment_token_expires_at' => null,
            'api_token_hash' => hash('sha256', 'dev_token_' . Str::random(40)),
            'ip_address' => fake()->ipv4(),
            'enrolled_at' => now()->subDays(rand(1, 30)),
            'last_seen_at' => now()->subMinutes(rand(1, 10)),
        ]);
    }

    /**
     * State for revoked device.
     */
    public function revoked(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => 'revoked',
            'hardware_uuid' => fake()->uuid(),
            'enrollment_token_hash' => null,
            'api_token_hash' => null,
            'enrolled_at' => now()->subDays(60),
            'last_seen_at' => now()->subDays(10),
        ]);
    }
}
