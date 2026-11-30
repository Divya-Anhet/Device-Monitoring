<?php

namespace Database\Factories;

use App\Models\Device;
use App\Models\DeviceAssignment;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DeviceAssignment>
 */
class DeviceAssignmentFactory extends Factory
{
    protected $model = DeviceAssignment::class;

    public function definition(): array
    {
        return [
            'device_id' => Device::factory(),
            'employee_id' => Employee::factory(),
            'previous_employee_id' => null,
            'assigned_by' => User::factory(),
            'assigned_at' => now()->subDays(rand(10, 100)),
            'ended_at' => null,
            'notes' => 'Assigned for corporate operations.',
        ];
    }

    public function reassigned(): static
    {
        return $this->state(fn () => [
            'previous_employee_id' => Employee::factory(),
            'ended_at' => now(),
            'notes' => 'Reassigned to another department.',
        ]);
    }
}
