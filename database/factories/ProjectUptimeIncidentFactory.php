<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\UptimeFailureReason;
use App\Enums\UptimeIncidentEndReason;
use App\Models\Project;
use App\Models\ProjectUptimeIncident;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * An open incident: the app answered 502 three minutes ago and has not since.
 *
 * @extends Factory<ProjectUptimeIncident>
 */
class ProjectUptimeIncidentFactory extends Factory
{
    protected $model = ProjectUptimeIncident::class;

    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            'started_at' => now()->subMinutes(3),
            'reason' => UptimeFailureReason::Http5xx,
            'status_code' => 502,
        ];
    }

    /** Ended as recovered $minutesDown after it started, whatever start the caller gives. */
    public function recovered(int $minutesDown = 10): static
    {
        return $this
            ->state(['ended_reason' => UptimeIncidentEndReason::Recovered])
            ->afterMaking(function (ProjectUptimeIncident $incident) use ($minutesDown): void {
                $incident->ended_at = $incident->started_at->addMinutes($minutesDown);
            });
    }
}
