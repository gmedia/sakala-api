<?php

declare(strict_types=1);

namespace App\Actions\Agent;

use App\Data\Agent\WorkloadProbesData;
use App\Enums\ProjectStatus;
use App\Enums\RuntimeStatus;
use App\Enums\UptimeFailureReason;
use App\Enums\UptimeProbeOutcome;
use App\Enums\UptimeStatus;
use App\Models\AgentNode;
use App\Models\Deployment;
use App\Models\Project;
use App\Models\ProjectUptimeState;
use App\Services\Uptime\UptimePolicy;
use App\Services\Uptime\UptimeTransitions;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Run the uptime state machine on one round of a node's checks
 * (`metadata.workloads.probes`), inside the heartbeat transaction after the
 * crash report, so a project that report marks crashed is already not
 * monitored.
 *
 * - Only the node serving a project's active deployment speaks for it, and
 *   only about that deployment; anything else is ignored.
 * - A project that is not `active` and `running`, or has a deployment in
 *   progress, is not monitored: its state becomes `not_monitored` and an
 *   open incident ends without an email.
 * - A round of at least 4 checks with half or more down says more about the
 *   node or its router than about the apps; it is ignored and logged
 *   (`uptime.platform_guard`).
 * - Down after UptimePolicy::failuresBeforeAlert() failed checks in a row,
 *   up again after UptimePolicy::successesBeforeRecovery() answered ones.
 * - In the steady state nothing is written but `last_checked_at`, at most
 *   every UptimePolicy::STEADY_WRITE_SECONDS.
 *
 * Lock order: node (the heartbeat) then uptime states, then incidents.
 * Projects and deployments are only read.
 */
final class RecordWorkloadProbesAction
{
    public function __construct(
        private readonly UptimePolicy $policy,
        private readonly UptimeTransitions $transitions,
    ) {}

    public function handleWithinTransaction(AgentNode $agent, WorkloadProbesData $report): void
    {
        if (! UptimePolicy::enabled() || $report->probes === []) {
            return;
        }

        $down = $report->downCount();

        if ($this->policy->isPlatformFailure(count($report->probes), $down)) {
            Log::warning('uptime.platform_guard', [
                'agent_node_id' => $agent->id,
                'probes' => count($report->probes),
                'down' => $down,
            ]);

            return;
        }

        $byProject = $this->freshProbesByProject($report);

        if ($byProject === []) {
            return;
        }

        // The workspace is what UserNotifier reads to find who to tell.
        /** @var Collection<int, Project> $projects */
        $projects = Project::query()
            ->whereKey(array_keys($byProject))
            ->whereNotNull('active_deployment_id')
            ->with('workspace')
            ->get();

        /** @var Collection<string, Deployment> $deployments */
        $deployments = Deployment::query()
            ->whereKey($projects->pluck('active_deployment_id')->all())
            ->where('agent_node_id', $agent->id)
            ->with('requester')
            ->get()
            ->keyBy('id');

        // Only projects whose active deployment this node serves; their
        // state rows are the only ones this heartbeat may lock.
        $projects = $projects
            ->filter(fn (Project $project): bool => $deployments->has((string) $project->active_deployment_id))
            ->values();

        if ($projects->isEmpty()) {
            return;
        }

        $deploying = Deployment::query()
            ->whereIn('project_id', $projects->pluck('id')->all())
            ->active()
            ->pluck('project_id')
            ->flip();

        /** @var Collection<string, ProjectUptimeState> $states */
        $states = ProjectUptimeState::query()
            ->whereKey($projects->pluck('id')->all())
            ->orderBy('project_id')
            ->lockForUpdate()
            ->get()
            ->keyBy('project_id');

        foreach ($projects as $project) {
            /** @var Deployment $deployment */
            $deployment = $deployments->get((string) $project->active_deployment_id);

            $probes = array_values(array_filter(
                $byProject[mb_strtolower($project->id)] ?? [],
                static fn (array $probe): bool => $probe['deployment_id'] === mb_strtolower($deployment->id),
            ));

            if ($probes === []) {
                continue;
            }

            $state = $states->get($project->id);

            if (! $this->monitored($project, $deploying->has($project->id))) {
                if ($state !== null && $state->status !== UptimeStatus::NotMonitored) {
                    $this->transitions->stopMonitoring($state, CarbonImmutable::now());
                    $state->save();
                }

                continue;
            }

            $this->record($state ?? $this->newState($project, $probes[0]['checked_at']), $project, $deployment, $probes);
        }
    }

    /**
     * Probes no older than the stale limit, a node clock running ahead
     * pulled back to now, grouped by lowercase project ID, oldest first.
     *
     * @return array<string, list<array{project_id: string, deployment_id: string, checked_at: CarbonImmutable, outcome: UptimeProbeOutcome, status_code: int|null, failure: UptimeFailureReason|null, duration_ms: int}>>
     */
    private function freshProbesByProject(WorkloadProbesData $report): array
    {
        $now = CarbonImmutable::now();
        $oldest = $now->subSeconds($this->policy->staleAfterSeconds());
        $byProject = [];

        foreach ($report->probes as $probe) {
            $checkedAt = $probe['checked_at']->min($now);

            if ($checkedAt->lessThan($oldest)) {
                continue;
            }

            $byProject[$probe['project_id']][] = [...$probe, 'checked_at' => $checkedAt];
        }

        return $byProject;
    }

    private function monitored(Project $project, bool $deploying): bool
    {
        return $project->status === ProjectStatus::Active
            && $project->runtime_status === RuntimeStatus::Running
            && ! $deploying;
    }

    private function newState(Project $project, CarbonImmutable $at): ProjectUptimeState
    {
        return new ProjectUptimeState([
            'project_id' => $project->id,
            'status' => UptimeStatus::Unknown,
            'consecutive_failures' => 0,
            'consecutive_successes' => 0,
            'status_since' => $at,
            'last_checked_at' => $at,
        ]);
    }

    /**
     * @param  non-empty-list<array{project_id: string, deployment_id: string, checked_at: CarbonImmutable, outcome: UptimeProbeOutcome, status_code: int|null, failure: UptimeFailureReason|null, duration_ms: int}>  $probes
     */
    private function record(ProjectUptimeState $state, Project $project, Deployment $deployment, array $probes): void
    {
        $lastWritten = $state->exists ? $state->last_checked_at : null;

        foreach ($probes as $probe) {
            // A check the state already took into account (a repeated round).
            if ($state->exists && $probe['checked_at']->lessThanOrEqualTo($state->last_checked_at)) {
                continue;
            }

            if ($state->status === UptimeStatus::NotMonitored) {
                $state->fill(['status' => UptimeStatus::Unknown, 'status_since' => $probe['checked_at']]);
            }

            $state->fill(['deployment_id' => $deployment->id, 'last_checked_at' => $probe['checked_at']]);

            if ($probe['outcome'] === UptimeProbeOutcome::Up) {
                $this->answered($state, $project, $deployment, $probe['checked_at']);
            } else {
                $this->failed($state, $project, $deployment, $probe);
            }
        }

        if ($this->shouldWrite($state, $lastWritten)) {
            $state->save();
        }
    }

    private function answered(ProjectUptimeState $state, Project $project, Deployment $deployment, CarbonImmutable $at): void
    {
        $threshold = $this->policy->successesBeforeRecovery();

        $state->fill([
            'consecutive_failures' => 0,
            'failing_since' => null,
            // Only the threshold matters; counting further would write every round.
            'consecutive_successes' => min($state->consecutive_successes + 1, $threshold),
        ]);

        if ($state->status === UptimeStatus::Down && $state->consecutive_successes >= $threshold) {
            $this->transitions->recover($state, $project, $deployment, $at);
        } elseif ($state->status === UptimeStatus::Unknown) {
            $state->fill(['status' => UptimeStatus::Up, 'status_since' => $at]);
        }
    }

    /**
     * @param  array{checked_at: CarbonImmutable, status_code: int|null, failure: UptimeFailureReason|null}  $probe
     */
    private function failed(ProjectUptimeState $state, Project $project, Deployment $deployment, array $probe): void
    {
        $state->fill([
            'consecutive_successes' => 0,
            'consecutive_failures' => min($state->consecutive_failures + 1, UptimePolicy::MAX_COUNTER),
            'failing_since' => $state->failing_since ?? $probe['checked_at'],
            'last_failure_reason' => $probe['failure'],
            'last_status_code' => $probe['status_code'],
            'last_failure_at' => $probe['checked_at'],
        ]);

        if ($state->consecutive_failures >= $this->policy->failuresBeforeAlert()
            && in_array($state->status, [UptimeStatus::Up, UptimeStatus::Unknown], true)) {
            $this->transitions->goDown($state, $project, $deployment);
        }
    }

    /**
     * A new state, any change besides the check time, or a check time
     * UptimePolicy::STEADY_WRITE_SECONDS after the one stored.
     */
    private function shouldWrite(ProjectUptimeState $state, ?CarbonImmutable $lastWritten): bool
    {
        if (! $state->exists || $lastWritten === null) {
            return true;
        }

        if ($state->isDirty(array_diff($state->getFillable(), ['last_checked_at']))) {
            return true;
        }

        return $lastWritten->diffInSeconds($state->last_checked_at) >= UptimePolicy::STEADY_WRITE_SECONDS;
    }
}
