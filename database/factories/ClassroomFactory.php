<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\ClassroomStatus;
use App\Models\Classroom;
use App\Models\Workspace;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Makes active classes on a new team host, without staff or a class link.
 *
 * @extends Factory<Classroom>
 */
class ClassroomFactory extends Factory
{
    public function definition(): array
    {
        return [
            'host_workspace_id' => Workspace::factory(),
            'name' => 'Pemrograman Web '.fake()->randomLetter(),
            'status' => ClassroomStatus::Active,
            'ends_at' => now()->addMonths(3),
            'archive_days' => 30,
            'asks_student_number' => false,
        ];
    }
}
