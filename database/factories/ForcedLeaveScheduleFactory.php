<?php

namespace Database\Factories;

use App\Models\Employee;
use App\Models\ForcedLeaveSchedule;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ForcedLeaveSchedule>
 */
class ForcedLeaveScheduleFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'employee_id' => Employee::factory(),
            'year' => 2027,
            'dates' => ['2027-03-01'],
            'coverage' => fake()->sentence(),
        ];
    }
}
