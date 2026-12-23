<?php

declare(strict_types=1);

namespace App\Services\Usage;

use App\Data\Usage\DayUsageData;
use App\Data\Usage\NodeUsageData;
use App\Enums\AgentCommandReportKind;
use App\Enums\AgentCommandStatus;
use App\Enums\AgentCommandType;
use App\Enums\DeploymentStatus;
use App\Enums\ServingMode;
use App\Models\AgentCommand;
use App\Models\AgentCommandReport;
use App\Models\AgentNodeCapacityHour;
use App\Models\Deployment;
use App\Models\DeploymentEvent;
use App\Models\Project;
use App\Models\ProjectMetricHour;
use App\Models\ProjectProcess;
use App\Services\Schedule\ScheduleRunOutcomeService;
use App\Support\Usage\CollectedHours;
use App\Support\Usage\UsageDay;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\JoinClause;

/**
 * Reads what one day used from its sources (docs/USAGE_METERING.md). Only
 * reads; it does not know who owned a project.
 */
final class DayUsageCollector
{
    /** No job runs this long (SchedulePolicy::MAX_TIMEOUT_SECONDS plus its lease), so an older claim cannot reach into the day. */
    private const JOB_LOOKBACK_DAYS = 1;

    private const JOB_CHUNK = 1000;

    public function collect(UsageDay $day, CarbonImmutable $now): DayUsageData
    {
        $usage = new DayUsageData;
        $collected = CollectedHours::of($day);

        $this->addContainerMinutes($usage, $day);
        $this->addJobs($usage, $day, $collected, $now);
        $this->addBuilds($usage, $day, $collected, $now);
        $this->addLiveDeployments($usage, $day);
        $this->addNodeCapacity($usage, $day);

        return $usage;
    }

    private function addContainerMinutes(DayUsageData $usage, UsageDay $day): void
    {
        $rows = $this->metricHours($day)
            ->groupBy('project_metric_hours.project_id', 'project_metric_hours.process', 'deployments.agent_node_id')
            ->toBase()
            ->selectRaw(<<<'SQL'
                project_metric_hours.project_id,
                project_metric_hours.process,
                deployments.agent_node_id,
                coalesce(sum(active_minutes), 0) as minutes,
                coalesce(sum(active_minutes * (memory_limit_bytes / 1048576)), 0) as memory_mb_minutes,
                coalesce(sum(active_minutes * cpu_percent_sum / sample_count), 0) / 100 as cpu_core_minutes
                SQL)
            ->get();

        foreach ($rows as $row) {
            $project = $usage->project((string) $row->project_id);
            $minutes = (int) $row->minutes;

            if ($row->process === ProjectProcess::WEB_PROCESS) {
                $project->webContainerMinutes += $minutes;
            } else {
                $project->workerContainerMinutes += $minutes;
            }

            $project->memoryMbMinutes += (int) $row->memory_mb_minutes;
            $project->cpuCoreMinutes += (float) $row->cpu_core_minutes;
            $project->nodes[(string) $row->agent_node_id] = true;
            $usage->node((string) $row->agent_node_id)->containerMinutes += $minutes;
        }

        $unknown = $this->metricHours($day)
            ->whereNull('project_metric_hours.active_minutes')
            ->groupBy('project_metric_hours.project_id')
            ->toBase()
            ->selectRaw('project_metric_hours.project_id, count(distinct project_metric_hours.bucket) as hours')
            ->get();

        foreach ($unknown as $row) {
            $usage->project((string) $row->project_id)->unknownHours = (int) $row->hours;
        }
    }

    /**
     * The day's hourly rows from hours in which metering collected data from
     * their node. While it is on, the heartbeat that brings a sample also
     * writes that hour, so only rows from while it was off are left out.
     *
     * @return Builder<ProjectMetricHour>
     */
    private function metricHours(UsageDay $day): Builder
    {
        return ProjectMetricHour::query()
            ->join('deployments', 'deployments.id', '=', 'project_metric_hours.deployment_id')
            ->join('agent_node_capacity_hours', static fn (JoinClause $join) => $join
                ->on('agent_node_capacity_hours.agent_node_id', '=', 'deployments.agent_node_id')
                ->on('agent_node_capacity_hours.hour', '=', 'project_metric_hours.bucket'))
            ->where('project_metric_hours.bucket', '>=', $day->start)
            ->where('project_metric_hours.bucket', '<', $day->end);
    }

    /**
     * From the RunJob commands, not from `schedule_runs`: those keep only the
     * newest `sakala.schedules.runs_kept` runs per schedule, fewer than a
     * frequent schedule has in a day, and go when the schedule or project is
     * deleted. A command stays until the project is purged. Its claim and its
     * end are the same moments as the run's `started_at` and `finished_at`.
     */
    private function addJobs(DayUsageData $usage, UsageDay $day, CollectedHours $collected, CarbonImmutable $now): void
    {
        AgentCommand::query()
            ->leftJoin('schedule_runs', 'schedule_runs.agent_command_id', '=', 'agent_commands.id')
            ->where('agent_commands.type', AgentCommandType::RunJob)
            ->where('agent_commands.claimed_at', '>=', $day->start->subDays(self::JOB_LOOKBACK_DAYS))
            ->where('agent_commands.claimed_at', '<', $day->end)
            ->select([
                'agent_commands.id',
                'agent_commands.project_id',
                'agent_commands.agent_node_id',
                'agent_commands.status',
                'agent_commands.claimed_at',
                'agent_commands.completed_at',
                'agent_commands.failed_at',
                'agent_commands.updated_at',
                'agent_commands.lease_expires_at',
                'agent_commands.result',
                'schedule_runs.finished_at as run_finished_at',
            ])
            ->withCasts(['run_finished_at' => 'immutable_datetime'])
            ->orderBy('agent_commands.id')
            ->chunk(self::JOB_CHUNK, function (Collection $commands) use ($usage, $collected, $now): void {
                $finished = $this->finishedJobs($commands);

                foreach ($commands as $command) {
                    if ($command->project_id === null || $command->claimed_at === null) {
                        continue;
                    }

                    $end = $this->jobEnd($command, $now);
                    $seconds = $collected->secondsWithin($command->claimed_at, $end);

                    if ($seconds > 0) {
                        $usage->project($command->project_id)->jobSeconds += $seconds;
                        $total = $end->getTimestamp() - $command->claimed_at->getTimestamp();
                        $this->addJobContainer($usage->node((string) $command->agent_node_id), $finished[$command->id] ?? [], $total, $seconds / $total);
                    }
                }
            });
    }

    /**
     * What the node said about each job's container when it ended: from the
     * command's result after a success, else from its `job.finished` event,
     * which a failed and a timed out job have too. Both stay as long as the
     * command. A job without either was cancelled, lost, never got a
     * container, or is still running.
     *
     * @param  Collection<int, AgentCommand>  $commands
     * @return array<string, array<string, mixed>>
     */
    private function finishedJobs(Collection $commands): array
    {
        $finished = $commands
            ->filter(static fn (AgentCommand $command): bool => is_int($command->result['duration_ms'] ?? null))
            ->mapWithKeys(static fn (AgentCommand $command): array => [$command->id => $command->result])
            ->all();

        AgentCommandReport::query()
            ->whereIn('agent_command_id', array_diff($commands->modelKeys(), array_keys($finished)))
            ->where('kind', AgentCommandReportKind::Event)
            ->where('type', ScheduleRunOutcomeService::JOB_FINISHED_EVENT)
            ->get(['id', 'agent_command_id', 'metadata'])
            ->each(static function (AgentCommandReport $report) use (&$finished): void {
                $finished[$report->agent_command_id] ??= $report->metadata ?? [];
            });

        return $finished;
    }

    /**
     * The node counts a job's container only while it runs, and that is
     * shorter than the job: from the claim to the finish it also looks up the
     * image, starts and removes the container, and reports. `duration_ms` is
     * the container's own time. After a timeout the container goes on until
     * the node killed it, some time before the finish; without a duration it
     * may have run all of the job or not at all. The middle of that range
     * counts, and half of its width is the doubt.
     *
     * @param  array<string, mixed>  $finished
     * @param  float  $share  Part of the job that falls in the day.
     */
    private function addJobContainer(NodeUsageData $node, array $finished, int $total, float $share): void
    {
        $duration = $finished['duration_ms'] ?? null;
        $known = is_int($duration) ? max(0.0, min((float) $total, $duration / CarbonInterface::MILLISECONDS_PER_SECOND)) : 0.0;
        $ended = is_int($duration) && ($finished['timed_out'] ?? false) !== true;
        $doubt = $ended ? 0.0 : ($total - $known) / 2;

        $node->jobRuns++;
        $node->jobContainerSeconds += ($known + $doubt) * $share;
        $node->jobContainerDoubtSeconds += $doubt * $share;
    }

    /**
     * A cancelled command records no end of its own. Its run has the exact
     * moment while it exists, then the last change of the row stands in, never
     * past the lease the job ran under.
     */
    private function jobEnd(AgentCommand $command, CarbonImmutable $now): CarbonInterface
    {
        $open = in_array($command->status, [AgentCommandStatus::Claimed, AgentCommandStatus::Running], true);
        $runFinishedAt = $command->getAttribute('run_finished_at');

        return $command->completed_at
            ?? $command->failed_at
            ?? ($runFinishedAt instanceof CarbonInterface ? $runFinishedAt : null)
            ?? ($open ? $now : $command->updated_at->min($command->lease_expires_at ?? $command->updated_at));
    }

    private function addBuilds(DayUsageData $usage, UsageDay $day, CollectedHours $collected, CarbonImmutable $now): void
    {
        Deployment::query()
            ->where('build_started_at', '<', $day->end)
            ->where(static fn (Builder $query): Builder => $query
                ->where('build_finished_at', '>', $day->start)
                ->orWhere(static fn (Builder $open): Builder => $open
                    ->whereNull('build_finished_at')
                    ->where(static fn (Builder $running): Builder => $running
                        ->whereNull('finished_at')
                        ->orWhere('finished_at', '>', $day->start))))
            ->select(['id', 'project_id', 'agent_node_id', 'build_started_at', 'build_finished_at', 'finished_at'])
            ->chunkById(500, function (Collection $deployments) use ($usage, $collected, $now): void {
                $observed = $this->observedBuilds($deployments);

                foreach ($deployments as $deployment) {
                    if ($deployment->build_started_at === null) {
                        continue;
                    }

                    // A container of a release without the column may have
                    // ended the build, during a rollout or after a rollback:
                    // then the deployment's own end is the closest there is.
                    $finishedAt = $deployment->build_finished_at ?? $deployment->finished_at ?? $now;
                    $seconds = $collected->secondsWithin($deployment->build_started_at, $finishedAt);
                    [$observedStart, $observedEnd] = $observed[$deployment->id] ?? [null, null];
                    $node = $usage->node((string) $deployment->agent_node_id);

                    if ($seconds > 0) {
                        $usage->project($deployment->project_id)->buildSeconds += $seconds;
                        $node->buildSeconds += $seconds;
                    }

                    if ($observedStart === null) {
                        $node->hasUnobservedBuild = true;
                    } else {
                        // A failed build has no later phase; the API's own end stands in.
                        $node->observedBuildSeconds += $collected->secondsWithin($observedStart, $observedEnd ?? $finishedAt);
                    }
                }
            });
    }

    /**
     * When each build started and which later phase ended it, by the clock of
     * the node (`deployment_events.occurred_at`).
     *
     * @param  Collection<int, Deployment>  $deployments
     * @return array<string, array{CarbonInterface|null, CarbonInterface|null}>
     */
    private function observedBuilds(Collection $deployments): array
    {
        $builds = [];
        $events = DeploymentEvent::query()
            ->whereIn('deployment_id', $deployments->modelKeys())
            ->whereNotNull('type')
            ->orderBy('occurred_at')
            ->orderBy('sequence')
            ->get(['id', 'deployment_id', 'type', 'occurred_at']);

        foreach ($events as $event) {
            $phase = DeploymentStatus::fromAgentEventType((string) $event->type);

            if ($phase === null || $phase->order() < DeploymentStatus::Building->order()) {
                continue;
            }

            [$start, $end] = $builds[$event->deployment_id] ?? [null, null];

            if ($phase === DeploymentStatus::Building) {
                $start ??= $event->occurred_at;
            } elseif ($start !== null) {
                $end ??= $event->occurred_at;
            }

            $builds[$event->deployment_id] = [$start, $end];
        }

        return $builds;
    }

    /**
     * The deployments that were live at some point of the day: the last one
     * that succeeded before it, and every one that succeeded in it. Their
     * nodes should have run the project's containers, so a node that was
     * silent all day shows as missing coverage and not as zero use. A project
     * deleted before the day has nothing to miss, and neither has a static
     * site served as files.
     */
    private function addLiveDeployments(DayUsageData $usage, UsageDay $day): void
    {
        $succeeded = static fn (): Builder => Deployment::query()
            ->where('deployments.status', DeploymentStatus::Succeeded)
            ->whereIn('deployments.project_id', Project::withTrashed()
                ->select('id')
                ->where(static fn (Builder $query): Builder => $query->whereNull('deleted_at')->orWhere('deleted_at', '>=', $day->start)));
        $lastBefore = $succeeded()
            ->where('finished_at', '<', $day->start)
            ->groupBy('project_id')
            ->selectRaw('project_id, max(sequence) as sequence');

        $live = $succeeded()
            ->joinSub($lastBefore, 'last_before', static fn (JoinClause $join) => $join
                ->on('last_before.project_id', '=', 'deployments.project_id')
                ->on('last_before.sequence', '=', 'deployments.sequence'))
            ->get(['deployments.project_id', 'deployments.agent_node_id', 'deployments.serving_mode'])
            ->concat($succeeded()
                ->where('finished_at', '>=', $day->start)
                ->where('finished_at', '<', $day->end)
                ->get(['project_id', 'agent_node_id', 'serving_mode']));

        foreach ($live as $deployment) {
            if ($deployment->serving_mode === ServingMode::Files) {
                continue;
            }

            $node = (string) $deployment->agent_node_id;
            $usage->project($deployment->project_id)->nodes[$node] = true;
            $usage->node($node)->hasLiveDeployment = true;
        }
    }

    private function addNodeCapacity(DayUsageData $usage, UsageDay $day): void
    {
        $hours = AgentNodeCapacityHour::query()
            ->where('hour', '>=', $day->start)
            ->where('hour', '<', $day->end)
            ->get();

        foreach ($hours as $hour) {
            $node = $usage->node($hour->agent_node_id);
            $node->coveredSeconds += $hour->covered_seconds;
            $node->heartbeatCount += $hour->heartbeat_count;
            $node->activeWorkloadSeconds += $hour->active_workload_seconds;

            if ($hour->metrics_rolled_up_at !== null) {
                $node->sampledMinutes += $hour->sampled_minutes;
            }
        }
    }
}
