<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\UptimeStatus;
use App\Models\Project;
use App\Models\ProjectUptimeState;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * An app that answered its last checks.
 *
 * @extends Factory<ProjectUptimeState>
 */
class ProjectUptimeStateFactory extends Factory
{
    protected $model = ProjectUptimeState::class;

    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            'status' => UptimeStatus::Up,
            'consecutive_failures' => 0,
            'consecutive_successes' => 1,
            'status_since' => now()->subHour(),
            'last_checked_at' => now(),
        ];
    }
}
