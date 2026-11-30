<?php

namespace Database\Factories;

use App\Models\Employee;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Employee>
 */
class EmployeeFactory extends Factory
{
    /**
     * The name of the factory's corresponding model.
     *
     * @var string
     */
    protected $model = Employee::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        static $counter = 1000;
        $counter++;

        return [
            'employee_id' => 'EMP-' . $counter,
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'department' => fake()->randomElement(['Engineering', 'Operations', 'Human Resources', 'Finance', 'Security', 'Information Technology']),
            'designation' => fake()->randomElement(['Software Engineer', 'Systems Administrator', 'Network Specialist', 'Security Analyst', 'DevOps Engineer']),
            'contact_number' => fake()->phoneNumber(),
            'status' => 'active',
            'joining_date' => fake()->dateTimeBetween('-3 years', 'now')->format('Y-m-d'),
        ];
    }

    /**
     * Indicate that the employee is inactive.
     */
    public function inactive(): static
    {
        return $this->state(fn () => [
            'status' => 'inactive',
        ]);
    }
}
