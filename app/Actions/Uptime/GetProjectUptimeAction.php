<?php

declare(strict_types=1);

namespace App\Actions\Uptime;

use App\Data\Uptime\ProjectUptimeData;
use App\Enums\ProjectStatus;
use App\Enums\RuntimeStatus;
use App\Enums\UptimeNotMonitoredReason;
use App\Enums\UptimeStatus;
use App\Models\Deployment;
use App\Models\Project;
use App\Models\ProjectUptimeIncident;
use App\Models\ProjectUptimeState;
use App\Services\Uptime\UptimePolicy;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * A project's uptime: the stored state, unless the project's own state
 * explains why it is not checked now (suspended, stopped, sleeping,
 * deploying, a static site served without a container, or a node without the
 * `workload-probes` capability), plus the
 * incidents of the last 7 days and the downtime they add up to.
 */
final class GetProjectUptimeAction
{
    public function __construct(
        private readonly UptimePolicy $policy,
    ) {}

    public function handle(Project $project): ProjectUptimeData
    {
        $now = CarbonImmutable::now();
        $windowStart = $now->subDays(UptimePolicy::INCIDENT_WINDOW_DAYS);
        $state = ProjectUptimeState::query()->find($project->id);
        $reason = $this->notMonitoredReason($project, $state);

        $inWindow = ProjectUptimeIncident::query()
            ->where('project_id', $project->id)
            ->where(fn (Builder $query) => $query->whereNull('ended_at')->orWhere('ended_at', '>=', $windowStart));

        $downtime = 0;

        foreach ((clone $inWindow)->get(['started_at', 'ended_at']) as $incident) {
            $from = $incident->started_at->max($windowStart);
            $until = ($incident->ended_at ?? $now)->min($now);
            $downtime += max(0, (int) $from->diffInSeconds($until));
        }

        return new ProjectUptimeData(
            status: $reason === null ? ($state->status ?? UptimeStatus::Unknown) : UptimeStatus::NotMonitored,
            notMonitoredReason: $reason,
            state: $state,
            downtimeSeconds: $downtime,
            incidents: $inWindow
                ->orderByDesc('started_at')
                ->limit(UptimePolicy::MAX_LISTED_INCIDENTS)
                ->get(),
            failuresBeforeAlert: $this->policy->failuresBeforeAlert(),
            successesBeforeRecovery: $this->policy->successesBeforeRecovery(),
        );
    }

    private function notMonitoredReason(Project $project, ?ProjectUptimeState $state): ?UptimeNotMonitoredReason
    {
        if ($project->status === ProjectStatus::Suspended) {
            return UptimeNotMonitoredReason::Suspended;
        }

        if ($project->runtime_status === RuntimeStatus::Sleeping) {
            return UptimeNotMonitoredReason::Sleeping;
        }

        if ($project->runtime_status === RuntimeStatus::Deploying
            || $project->deployments()->active()->exists()) {
            return UptimeNotMonitoredReason::Deploying;
        }

        if ($project->status !== ProjectStatus::Active
            || $project->runtime_status !== RuntimeStatus::Running
            || $project->active_deployment_id === null) {
            return UptimeNotMonitoredReason::Stopped;
        }

        $deployment = Deployment::query()->with('agentNode')->find($project->active_deployment_id);

        if ($deployment?->servesFiles() === true) {
            return UptimeNotMonitoredReason::StaticFiles;
        }

        $node = $deployment?->agentNode;

        if ($node === null || ! $node->hasCapability(UptimePolicy::CAPABILITY)) {
            return UptimeNotMonitoredReason::NodeUnsupported;
        }

        return $state?->status === UptimeStatus::NotMonitored
            ? UptimeNotMonitoredReason::NoRecentChecks
            : null;
    }
}
